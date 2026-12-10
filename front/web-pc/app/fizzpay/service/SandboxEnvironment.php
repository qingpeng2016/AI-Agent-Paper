<?php

declare(strict_types=1);

namespace app\fizzpay\service;

use think\Request;

/** 根据访问域名 / IP 判定是否为沙盒（见 fizzpay_sandbox_host）。 */
final class SandboxEnvironment
{
    public function __construct(private Team $team) {}

    public function isRequestSandbox(Request $request): bool
    {
        return $this->isSandboxHost((string) $request->host());
    }

    public function isSandboxHost(string $host): bool
    {
        $host = strtolower(trim($host));
        if ($host === '') {
            return false;
        }
        if (str_contains($host, ':')) {
            $host = (string) preg_replace('/:\d+$/', '', $host);
        }
        $host = trim($host, '[]');

        return (bool) $this->team->one(
            'SELECT 1 FROM fizzpay_sandbox_host WHERE active=1 AND host=? LIMIT 1',
            [$host],
        );
    }
}