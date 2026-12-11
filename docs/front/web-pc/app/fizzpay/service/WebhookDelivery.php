<?php

declare(strict_types=1);

namespace app\fizzpay\service;

final class WebhookDelivery
{
    private const MAX_ATTEMPTS = 8;

    public function __construct(private Team $team, private bool $localOnly = false) {}

    public function process(int $limit = 50): int
    {
        $count = 0;
        while ($count < $limit && ($event = $this->claim())) {
            $sent = $this->send($event);
            $attempts = (int) $event['attempts'];
            $state = $sent ? 'DELIVERED' : ($attempts >= self::MAX_ATTEMPTS ? 'FAILED' : 'PENDING');
            $next = gmdate('Y-m-d H:i:s', time() + 30 * 2 ** max(0, $attempts - 1));
            $this->team->rows("UPDATE fizzpay_webhook_event SET state=?,next_attempt_at=? WHERE id=? AND state='SENDING' AND attempts=?", [$state, $next, $event['id'], $attempts]);
            ++$count;
        }
        return $count;
    }

    private function claim(): array
    {
        return $this->team->tx(function (): array {
            $this->team->rows("UPDATE fizzpay_webhook_event SET state='FAILED' WHERE state='SENDING' AND attempts>=? AND next_attempt_at<=UTC_TIMESTAMP()", [self::MAX_ATTEMPTS]);
            $event = $this->team->one("SELECT e.*,c.public_id FROM fizzpay_webhook_event e JOIN fizzpay_credential c ON c.id=e.credential_id WHERE e.state IN ('PENDING','SENDING') AND e.next_attempt_at<=UTC_TIMESTAMP() AND e.attempts<? ORDER BY e.next_attempt_at,e.id LIMIT 1 FOR UPDATE SKIP LOCKED", [self::MAX_ATTEMPTS]);
            if ($event) {
                $this->team->rows("UPDATE fizzpay_webhook_event SET state='SENDING',attempts=attempts+1,next_attempt_at=UTC_TIMESTAMP()+INTERVAL 1 MINUTE WHERE id=?", [$event['id']]);
                ++$event['attempts'];
            }
            return $event;
        });
    }

    private function send(array $event): bool
    {
        $url = $event['destination'];
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');
        $scheme = $parts['scheme'] ?? '';
        if (!$host || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) return false;
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        if ($this->localOnly) {
            if ($scheme !== 'http' || !in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)) return false;
            $address = $host === '[::1]' ? '[::1]' : '127.0.0.1';
        } else {
            if ($scheme !== 'https' || $port !== 443) return false;
            $addresses = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? [$host] : gethostbynamel($host);
            $public = array_filter($addresses ?: [], static fn (string $ip): bool => (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE));
            $address = reset($public);
            if (!$address) return false;
        }
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $event['payload'],
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'X-Finconnectx-Credential-Id: ' . $event['public_id'],
                'X-Finconnectx-Event-Id: ' . $event['event_id'],
                'X-Finconnectx-Signature: ' . $event['signature'],
            ],
            CURLOPT_RESOLVE => $host === 'localhost' || !$this->localOnly ? ["$host:$port:$address"] : [],
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_WRITEFUNCTION => static fn ($curl, string $chunk): int => strlen($chunk),
        ]);
        $result = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        return $result !== false && $status >= 200 && $status < 300;
    }
}
