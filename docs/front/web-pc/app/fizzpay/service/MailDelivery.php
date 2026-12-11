<?php

declare(strict_types=1);

namespace app\fizzpay\service;

final class MailDelivery
{
    private static ?string $lastError = null;

    public static function lastError(): ?string
    {
        return self::$lastError;
    }

    public static function send(string $to, string $subject, string $text, ?string $html = null): bool
    {
        $html ??= self::plainToHtml($text);
        $key = MailPostbox::resendApiKey();
        if (is_string($key) && $key !== '') {
            return self::viaResend($key, $to, $subject, $html, $text);
        }
        return mail($to, $subject, $text);
    }

    public static function fromAddress(): string
    {
        return MailPostbox::fromAddress();
    }

    public static function actionHtml(string $title, string $lead, string $link, string $button): string
    {
        $safeTitle = htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeLead = htmlspecialchars($lead, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeLink = htmlspecialchars($link, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeButton = htmlspecialchars($button, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return <<<HTML
<!doctype html><html lang="zh-CN"><body style="font-family:system-ui,sans-serif;line-height:1.5;color:#1a1a1a">
<p style="margin:0 0 12px;font-size:18px;font-weight:600">{$safeTitle}</p>
<p style="margin:0 0 16px">{$safeLead}</p>
<p style="margin:0 0 20px"><a href="{$safeLink}" style="display:inline-block;padding:10px 18px;background:#196e5c;color:#fff;text-decoration:none;border-radius:6px;font-weight:600">{$safeButton}</a></p>
<p style="margin:0;font-size:13px;color:#666">若按钮无法打开，请复制此链接到浏览器：<br><span style="word-break:break-all">{$safeLink}</span></p>
</body></html>
HTML;
    }

    private static function plainToHtml(string $text): string
    {
        return '<p>' . nl2br(htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) . '</p>';
    }

    private static function viaResend(string $apiKey, string $to, string $subject, string $html, string $text): bool
    {
        self::$lastError = null;
        if (!extension_loaded('curl')) {
            self::$lastError = '服务器未启用 curl，无法调用 Resend';
            error_log('MailDelivery: curl extension required for Resend');
            return false;
        }
        $payload = json_encode([
            'from' => self::fromAddress(),
            'to' => [$to],
            'subject' => $subject,
            'html' => $html,
            'text' => $text,
        ], JSON_THROW_ON_ERROR);
        $ch = curl_init('https://api.resend.com/emails');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $apiKey,
                'Content-Type: application/json',
            ],
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($body === false || $err !== '') {
            self::$lastError = '连接 Resend 失败：' . $err;
            error_log('MailDelivery Resend curl error: ' . $err);
            return false;
        }
        if ($code < 200 || $code >= 300) {
            $decoded = is_string($body) ? json_decode($body, true) : null;
            $api = is_array($decoded) ? (string) ($decoded['message'] ?? $body) : (string) $body;
            if ($code === 403 && str_contains($api, 'own email address')) {
                self::$lastError = 'Resend 测试发信地址仅允许发到您注册 Resend 的邮箱（如 Gmail）。发到 QQ/163 等需先在 Resend 验证自有域名并更新邮局发件人。';
            } else {
                self::$lastError = '邮件服务错误（HTTP ' . $code . '）：' . $api;
            }
            error_log('MailDelivery Resend HTTP ' . $code . ': ' . $body);
            return false;
        }
        return true;
    }
}