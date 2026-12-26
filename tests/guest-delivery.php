<?php

declare(strict_types=1);

namespace App;

// Reuse the existing in-memory SMTP, HTTP, marker and table doubles. No framework bootstrap.
ob_start();
require __DIR__ . '/alerts-offline.php';
ob_end_clean();
$previous = Fixture::$n;
require dirname(__DIR__) . '/app/GuestRules.php';
require dirname(__DIR__) . '/app/GuestDelivery.php';

final class Portal
{
    public static array $flags = ['allow_sub' => 1, 'monitor_enabled' => 1];
    public static function settings(): array { return self::$flags; }
}
final class GuestSubscriptions
{
    public static array $state = ['enabled' => true, 'revision' => 1, 'channels' => GuestRules::CHANNELS];
    public static function supported(): bool { return true; }
    public static function lab(): bool { return config('app.preview', true); }
    public static function state(): array { return self::$state; }
    public static function unsubscribePath(object $row): string
    {
        return '/guest/unsubscribe#' . str_repeat('b', 64);
    }
}
final class GuestCryptStub
{
    public static function decryptString(string $value): string
    {
        if ($value !== 'fixture-encrypted') {
            throw new \InvalidArgumentException();
        }
        return 'guest@example.invalid';
    }
}
class_alias(GuestCryptStub::class, 'Illuminate\Support\Facades\Crypt');
Fixture::$config['app.key'] = 'test-only';
$tables['guest_delivery_jobs'] = $tables['guest_subscriptions'] = [];
$guestJobs =& $tables['guest_delivery_jobs'];
$guestRows =& $tables['guest_subscriptions'];
$tables['subscriptions as s'] = [];
$tables['products'][6]['allow_sub'] = 1;
$tables['settings'][0]['val'] = json_encode('email,ft,tg,bark,pushplus');
$email = 'guest@example.invalid';
$guestRows[1] = [
    'id' => 1, 'preview' => 0, 'status' => 'active', 'product_id' => 6, 'updated_at' => $now,
    'channel' => 'email', 'restock' => 1, 'price_drop' => 1, 'period' => 'yearly', 'threshold' => '120',
    'target_cipher' => 'fixture-encrypted',
    'target_ref' => hash_hmac('sha256', "guest-channel\0email\0" . $email, config('app.key')),
];
$guestRows[2] = ['id' => 2, 'preview' => 1] + $guestRows[1];
$guestRows[3] = ['id' => 3, 'status' => 'paused'] + $guestRows[1];
$guestRows[4] = ['id' => 4, 'status' => 'cancelled'] + $guestRows[1];
$attempts = Fixture::$attempts;
$check(!Delivery::guestChannels() && Delivery::guestSend('email', $email, '111111', 1)[0] === 'cancelled', 'preview hard stop');
Fixture::$config['app.preview'] = false;
Fixture::$config['app.alerts_enabled'] = false;
$check(!Delivery::guestChannels() && !GuestDelivery::activeChannels(), 'master disabled');
Fixture::$config['app.alerts_enabled'] = true;
$check(count(Delivery::guestChannels()) === 5, 'five personal channels, no public route');
$oldKeys = Fixture::$keys;
Fixture::$keys = [];
$check(!in_array('telegram', Delivery::guestChannels(), true), 'no bot configured');
Fixture::$keys = $oldKeys;
unset(Fixture::$config['mail.mailers.inventory_smtp.scheme']);
$check(!in_array('email', Delivery::guestChannels(), true), 'no verified SMTP transport');
Fixture::$config['mail.mailers.inventory_smtp.scheme'] = 'smtps';
$tables['settings'][0]['val'] = json_encode('email');
$check(Delivery::guestChannels() === ['email'], 'global channel filters');
$check(Delivery::guestSend('email', $email, 'https://example.org', 1)[0] === 'cancelled', 'never forward arbitrary content');
$check(Delivery::guestSend('email', $email, '123456', 0)[0] === 'cancelled', 'no invalid challenge id');
$check(Delivery::guestSend('webhook', $email, '123456', 1)[0] === 'cancelled', 'no public broadcast');
GuestSubscriptions::$state['enabled'] = false;
$check(Delivery::guestSend('email', $email, '123456', 1)[0] === 'cancelled', 'guest control');
GuestSubscriptions::$state['enabled'] = true;
$check(Fixture::$attempts === $attempts, 'no attempts before opt-in');
$check(Delivery::guestSend('email', $email, '123456', 1)[0] === 'sent'
    && str_contains(end(Fixture::$bodies), '123456') && !str_contains(end(Fixture::$bodies), 'http'), 'fixed OTP template');
$next = static function () use (&$tables): int {
    $id = count($tables['events']) + 1;
    $tables['events'][$id] = ['id' => $id] + $tables['events'][1];
    Delivery::enqueue('restock', $id, 6);
    return $id;
};
$nlog = count($tables['alert_log']);
$event = $next();
Delivery::enqueue('restock', $event, 6);
$check(count($guestJobs) === 1 && $guestJobs[1]['subscription_id'] === 1, 'active non-preview subscription, idempotent enqueue');
$check(!preg_match('~guest@example|fixture-encrypted|target_ref|https:|unsubscribe~', json_encode($guestJobs)), 'only references in outbox');
$check(Delivery::tick()['sent'] === 1 && Delivery::tick()['sent'] === 0, 'single guest dispatch');
$body = end(Fixture::$bodies);
$check(substr_count($body, 'https://') === 2 && str_contains($body, 'https://unit.example.com/go/6')
    && str_contains($body, 'https://unit.example.com/guest/unsubscribe#') && !str_contains($body, 'aff.php'), 'trusted go + opt-out only');
$check(count($tables['alert_log']) === $nlog, 'never log as a registered user');
$next();
$guestRows[1]['status'] = 'paused';
$check(Delivery::tick()['cancelled'] === 1, 'paused before dispatch');
$guestRows[1]['status'] = 'active';
$next();
GuestSubscriptions::$state['revision']++;
$check(Delivery::tick()['cancelled'] === 1, 'configuration changed');
$next();
Portal::$flags['allow_sub'] = 0;
$check(Delivery::tick()['cancelled'] === 1, 'global subscription switch');
Portal::$flags['allow_sub'] = 1;
$next();
$tables['products'][6]['allow_sub'] = 0;
$check(Delivery::tick()['cancelled'] === 1, 'product subscription switch');
$tables['products'][6]['allow_sub'] = 1;
$next();
$tables['vendors'][5]['notify'] = 0;
$check(Delivery::tick()['cancelled'] === 1, 'vendor switch');
$tables['vendors'][5]['notify'] = 1;
$next();
$guestRows[1]['target_cipher'] = 'invalid';
$check(Delivery::tick()['cancelled'] === 1, 'failed decryption never targets another recipient');
$guestRows[1]['target_cipher'] = 'fixture-encrypted';
$next();
$row = $guestRows[1];
unset($guestRows[1]);
$check(Delivery::tick()['cancelled'] === 1, 'deleted before dispatch');
$guestRows[1] = $row;
$price = (object) $tables['price_observations'][3];
$guestRows[1]['threshold'] = '90';
Delivery::enqueue('price', 3, 6, $price);
$check(Delivery::tick()['sent'] === 0, 'price above target');
$guestRows[1]['threshold'] = '120';
Delivery::enqueue('price', 3, 6, $price);
$check(Delivery::tick()['sent'] === 1 && str_contains(end(Fixture::$bodies), '99.9900'), 'threshold crossed, private dispatch');
$next();
$guestJobs[count($guestJobs)]['created_at'] = '2000-01-01 00:00:00';
$check(Delivery::tick()['expired'] === 1, 'stale events never replay');
$next();
$tables['products'][6]['stock'] = 0;
$check(Delivery::tick()['cancelled'] === 1, 'out of stock again');
$tables['products'][6]['stock'] = 1;
$next();
$next();
$check(Delivery::tick(1)['cancelled'] === 1 && Delivery::tick(1)['sent'] === 1, 'batch limit, latest event wins');
echo 'guest-delivery OK / ' . (Fixture::$n - $previous) . " assertions / network=0 / writes=in-memory / notifications=0\n";
