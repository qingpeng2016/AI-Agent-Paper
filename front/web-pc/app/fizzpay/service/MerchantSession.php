<?php

declare(strict_types=1);

namespace app\fizzpay\service;

use DomainException;

final class MerchantSession
{
    public const COOKIE = 'fizzpay_merchant';

    public static function start(): void
    {
        session_name(self::COOKIE);
        session_set_cookie_params([
            'httponly' => true,
            'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'samesite' => 'Lax',
            'path' => '/',
        ]);
        ini_set('session.use_strict_mode', '1');
        session_start();
    }

    public static function establish(array $user, int $merchantId): void
    {
        session_regenerate_id(true);
        $_SESSION = [
            'uid' => (int) $user['user_id'],
            'merchant_id' => $merchantId,
            'version' => (int) $user['version'],
            'credential' => hash('sha256', $user['password']),
            'csrf' => bin2hex(random_bytes(32)),
        ];
        LoginPortal::remember('merchant');
    }

    public static function clear(): void
    {
        session_regenerate_id(true);
        $_SESSION = [];
        LoginPortal::remember('merchant');
    }

    public static function access(Team $team): array
    {
        $uid = (int) ($_SESSION['uid'] ?? 0);
        $merchantId = (int) ($_SESSION['merchant_id'] ?? 0);
        $user = $uid && $merchantId ? $team->identity($uid) : [];
        if (!$user || $user['version'] != ($_SESSION['version'] ?? null)
            || !hash_equals(hash('sha256', $user['password']), $_SESSION['credential'] ?? '')) {
            return [];
        }
        try {
            return ['user' => $user, 'context' => $team->context($uid, $merchantId), 'csrf' => $_SESSION['csrf']];
        } catch (DomainException) {
            return [];
        }
    }

    public static function consoleUrl(?string $page = null): string
    {
        $home = '/fizzpay/console/index.html';
        return $page === null ? $home : $home . '#/fizzpay/console/panel.html?page=' . rawurlencode($page);
    }

    public static function canViewOverview(array $context): bool
    {
        $rights = $context['rights'] ?? [];
        return in_array('dashboard', $rights, true) || in_array('balance', $rights, true);
    }

    public static function consoleModuleUrl(string $node, string $page): string
    {
        return self::consoleUrl() . '#/' . $node . '.html?' . http_build_query(['page' => $page, 'merchant' => '1', 'panel' => '1']);
    }

    /** 登录后及无 hash 进入控制台时的默认落地页 */
    public static function landingUrl(array $context): string
    {
        if (self::canViewOverview($context)) {
            return self::consoleModuleUrl('fizzpay/account/index', 'overview');
        }
        if (Team::canViewPage($context, 'members')) {
            return self::consoleUrl('members');
        }
        return self::consoleUrl('profile');
    }
}
