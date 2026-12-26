<?php

declare(strict_types=1);

namespace App;

use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/** Site overrides are never mixed with environment credentials or cached mailers. */
final class DeliverySmtp
{
    public static function send(
        #[\SensitiveParameter] array $keys, #[\SensitiveParameter] string $to,
        string $title, #[\SensitiveParameter] string $body
    ): array {
        if (!Alerts::readySince() || !DeliveryTransport::siteSmtp($keys)
            || !DeliveryTransport::valid('email', $to, $keys)) {
            return ['cancelled', '站点 SMTP 未就绪'];
        }
        $host = strtolower($keys['smtp_host']);
        $ips = @gethostbynamel($host . '.');
        if (!$ips) {
            return ['retry', '无法解析邮件服务地址'];
        }
        foreach ($ips as $ip) {
            if (!Monitor::publicIp($ip)) {
                return ['failed', '站点 SMTP 仅支持公网地址'];
            }
        }
        // Pin the validated address while verifying the certificate for the original host.
        $transport = new EsmtpTransport($ips[0], 465, true);
        $stream = $transport->getStream();
        $stream->setTimeout(10);
        $stream->setStreamOptions(['ssl' => ['peer_name' => $host, 'SNI_enabled' => true,
            'verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false]]);
        $transport->setUsername($keys['smtp_username']);
        $transport->setPassword($keys['smtp_password']);
        $mail = (new Email())->from(new Address($keys['smtp_from'], $keys['smtp_name'] ?? '库存提醒'))
            ->to(trim($to))->subject($title)->text($body);
        return $transport->send($mail) ? ['sent', 'SMTP 已接受'] : ['uncertain', 'SMTP 未返回送达结果'];
    }
}
