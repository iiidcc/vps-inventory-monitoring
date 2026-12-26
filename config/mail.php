<?php

// Keep the default mailer inert even in production. Only the CLI worker can
// explicitly request inventory_smtp, which does not exist at all in preview.
$mail = ['default' => 'array', 'mailers' => ['array' => ['transport' => 'array']]];
if (env('APP_PREVIEW', true) === false && env('APP_ENV') === 'production'
    && env('DB_PRODUCTION_DATABASE') && env('DB_DATABASE') === env('DB_PRODUCTION_DATABASE') && env('ALERTS_ENABLED', false) === true) {
    $mail['inventory_webhook_hosts'] = env('DELIVERY_WEBHOOK_HOSTS', '');
}
if (env('APP_PREVIEW', true) === false && env('APP_ENV') === 'production'
    && env('DB_PRODUCTION_DATABASE') && env('DB_DATABASE') === env('DB_PRODUCTION_DATABASE') && env('ALERTS_ENABLED', false) === true
    && env('MAIL_HOST') && env('MAIL_USERNAME') && env('MAIL_PASSWORD')
    && (int) env('MAIL_PORT', 465) === 465 && filter_var(env('MAIL_FROM_ADDRESS'), FILTER_VALIDATE_EMAIL)) {
    $mail['mailers']['inventory_smtp'] = [
        'transport' => 'smtp', 'scheme' => 'smtps', 'host' => env('MAIL_HOST'), 'port' => 465,
        'username' => env('MAIL_USERNAME'), 'password' => env('MAIL_PASSWORD'), 'timeout' => 10,
        'verify_peer' => true,
    ];
    $mail['from'] = ['address' => env('MAIL_FROM_ADDRESS'), 'name' => '库存提醒'];
}
return $mail;
