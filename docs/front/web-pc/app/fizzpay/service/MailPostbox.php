<?php

declare(strict_types=1);

namespace app\fizzpay\service;

use PDO;
use Throwable;

final class MailPostbox
{
    /** @var array<string, mixed>|null|false */
    private static array|null|false $row = null;

    public static function ensureSchema(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS fizzpay_mail_postbox (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    provider VARCHAR(32) NOT NULL DEFAULT 'resend',
    resend_api_key TEXT NULL,
    from_address VARCHAR(254) NOT NULL DEFAULT 'FizzPay <onboarding@resend.dev>',
    team_public_url VARCHAR(500) NOT NULL DEFAULT '',
    local_mail_dir VARCHAR(500) NOT NULL DEFAULT '',
    active TINYINT NOT NULL DEFAULT 1,
    changed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL);
        $exists = $pdo->query('SELECT id FROM fizzpay_mail_postbox WHERE id=1')->fetch();
        if (!$exists) {
            $pdo->exec("INSERT INTO fizzpay_mail_postbox(id,provider,active) VALUES(1,'resend',1)");
        }
    }

    /** @return array<string, mixed>|null */
    public static function row(): ?array
    {
        if (self::$row === false) {
            return null;
        }
        if (is_array(self::$row)) {
            return self::$row;
        }
        try {
            $pdo = Database::connect();
            self::ensureSchema($pdo);
            $row = $pdo->query('SELECT * FROM fizzpay_mail_postbox WHERE id=1 AND active=1 LIMIT 1')->fetch();
            self::$row = is_array($row) ? $row : false;
        } catch (Throwable) {
            self::$row = false;
        }
        return is_array(self::$row) ? self::$row : null;
    }

    public static function resendApiKey(): ?string
    {
        $row = self::row();
        if ($row && is_string($row['resend_api_key'] ?? null) && $row['resend_api_key'] !== '') {
            try {
                return Identity::decrypt($row['resend_api_key']);
            } catch (Throwable) {
                return null;
            }
        }
        $env = getenv('RESEND_API_KEY');

        return is_string($env) && $env !== '' ? $env : null;
    }

    public static function fromAddress(): string
    {
        $row = self::row();
        if ($row && is_string($row['from_address'] ?? null) && $row['from_address'] !== '') {
            return $row['from_address'];
        }
        $env = getenv('RESEND_FROM');

        return is_string($env) && $env !== '' ? $env : 'FizzPay <onboarding@resend.dev>';
    }

    public static function teamPublicUrl(): ?string
    {
        $row = self::row();
        if ($row && is_string($row['team_public_url'] ?? null) && $row['team_public_url'] !== '') {
            return $row['team_public_url'];
        }
        $env = getenv('TEAM_PUBLIC_URL');

        return is_string($env) && $env !== '' ? $env : null;
    }

    public static function localMailDir(): ?string
    {
        $row = self::row();
        if ($row && is_string($row['local_mail_dir'] ?? null) && $row['local_mail_dir'] !== '') {
            return $row['local_mail_dir'];
        }
        $env = getenv('TEAM_LOCAL_MAIL_DIR');

        return is_string($env) && $env !== '' ? $env : null;
    }

    public static function publicOrigin(): ?string
    {
        $base = self::teamPublicUrl();
        if (!$base) {
            $base = getenv('FIZZPAY_PUBLIC_URL') ?: null;
        }
        if (!is_string($base) || $base === '') {
            return null;
        }
        $parts = parse_url($base);
        if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';

        return $parts['scheme'] . '://' . $parts['host'] . $port;
    }

    public static function save(PDO $pdo, string $apiKey, string $from, string $teamPublicUrl, string $localDir = ''): void
    {
        self::ensureSchema($pdo);
        $sealed = $apiKey === '' ? null : Identity::encrypt($apiKey);
        $pdo->prepare('UPDATE fizzpay_mail_postbox SET provider=?,resend_api_key=?,from_address=?,team_public_url=?,local_mail_dir=?,active=1 WHERE id=1')
            ->execute(['resend', $sealed, $from, $teamPublicUrl, $localDir]);
        self::$row = null;
    }
}