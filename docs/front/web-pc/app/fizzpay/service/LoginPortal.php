<?php

declare(strict_types=1);

namespace app\fizzpay\service;

use think\Request;

final class LoginPortal
{
    public const COOKIE = 'fizzpay_console';

    public static function remember(string $console): void
    {
        if (!in_array($console, ['ops', 'merchant', 'admin'], true)) {
            return;
        }
        $secure = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        setcookie(self::COOKIE, $console, [
            'expires' => time() + 86400 * 400,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        $_COOKIE[self::COOKIE] = $console;
    }

    public static function forget(): void
    {
        $secure = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        setcookie(self::COOKIE, '', [
            'expires' => time() - 3600,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        unset($_COOKIE[self::COOKIE]);
    }

    public static function loginRoute(Request $request): string
    {
        $path = ltrim($request->pathinfo(), '/');
        if (str_starts_with($path, 'fizzpayadmin/')) {
            return 'fizzpayadmin/login/index';
        }
        if (str_starts_with($path, 'fizzpay/') && ($request->cookie(self::COOKIE) === 'merchant' || str_starts_with($path, 'fizzpay/console'))) {
            return '/team.php?p=login';
        }
        return match ($request->cookie(self::COOKIE)) {
            'ops' => 'fizzpayadmin/login/index',
            'merchant' => '/team.php?p=login',
            default => 'admin/login/index',
        };
    }

    public static function loginUrl(Request $request): string
    {
        $route = self::loginRoute($request);
        if (preg_match('#^(/|https?://)#', $route)) {
            return $route;
        }
        return sysuri($route, [], false);
    }
}