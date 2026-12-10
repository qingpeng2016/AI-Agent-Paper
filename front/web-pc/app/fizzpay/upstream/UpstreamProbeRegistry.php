<?php

declare(strict_types=1);

namespace app\fizzpay\upstream;

use app\fizzpay\upstream\bkpay\BkPayUpstreamProbe;
use app\fizzpay\upstream\gate\GateUpstreamProbe;
use DomainException;

final class UpstreamProbeRegistry
{
    public const ADAPTER_MOCK_PAYIN = 'internal.mock.payin';
    public const ADAPTER_GATE_OPENPLATFORM = 'gate.openplatform.v1';
    public const ADAPTER_BKPAY_OPENAPI = 'bkpay.openapi.v1';

    /** @var array<string, class-string<UpstreamProbeInterface>> */
    private const ADAPTER_MAP = [
        self::ADAPTER_GATE_OPENPLATFORM => GateUpstreamProbe::class,
        self::ADAPTER_BKPAY_OPENAPI => BkPayUpstreamProbe::class,
    ];

    public static function supportsAdapter(string $adapterCode): bool
    {
        $adapterCode = self::normAdapter($adapterCode);

        return $adapterCode !== '' && isset(self::ADAPTER_MAP[$adapterCode]);
    }

    public static function supports(string $provider): bool
    {
        return self::supportsAdapter(self::adapterCodeFromProvider($provider));
    }

    /**
     * @return list<array{id: string, label: string, method: string, path: string, desc: string, fields: list<array{name: string, label: string, required: bool, placeholder?: string}>}>
     */
    public static function operationsForAdapter(string $adapterCode): array
    {
        return self::instanceAdapter($adapterCode)->operations();
    }

    public static function operations(string $provider): array
    {
        return self::operationsForAdapter(self::adapterCodeFromProvider($provider));
    }

    /**
     * @param array<string, mixed> $channel
     * @param array<string, mixed> $params
     *
     * @return array{ok: bool, operation: string, request: array, response: mixed, error?: string}
     */
    public static function runAdapter(string $adapterCode, array $channel, string $operationId, array $params): array
    {
        return self::instanceAdapter($adapterCode)->run($channel, $operationId, $params);
    }

    public static function run(string $provider, array $channel, string $operationId, array $params): array
    {
        return self::runAdapter(self::adapterCodeFromProvider($provider), $channel, $operationId, $params);
    }

    /**
     * @param array<string, mixed> $channel
     * @param array<string, mixed> $params
     *
     * @return array{curl: string, effectiveParams: array<string, string>}
     */
    public static function curlPreviewAdapter(string $adapterCode, array $channel, string $operationId, array $params): array
    {
        return self::instanceAdapter($adapterCode)->curlPreview($channel, $operationId, $params);
    }

    public static function curlPreview(string $provider, array $channel, string $operationId, array $params): array
    {
        return self::curlPreviewAdapter(self::adapterCodeFromProvider($provider), $channel, $operationId, $params);
    }

    public static function adapterCodeFromProvider(string $provider): string
    {
        $provider = self::norm($provider);
        if ($provider === 'mock') {
            return self::ADAPTER_MOCK_PAYIN;
        }
        if ($provider === 'gate' || $provider === 'gatepay') {
            return self::ADAPTER_GATE_OPENPLATFORM;
        }
        if ($provider === 'bkpay') {
            return self::ADAPTER_BKPAY_OPENAPI;
        }

        return '';
    }

    private static function instanceAdapter(string $adapterCode): UpstreamProbeInterface
    {
        $adapterCode = self::normAdapter($adapterCode);
        if ($adapterCode === '' || !isset(self::ADAPTER_MAP[$adapterCode])) {
            throw new DomainException('该上游接入暂未开放 OpenAPI 联调（adapter=' . $adapterCode . '）');
        }
        $class = self::ADAPTER_MAP[$adapterCode];

        return new $class();
    }

    private static function normAdapter(string $code): string
    {
        return strtolower(trim($code));
    }

    private static function norm(string $provider): string
    {
        $provider = strtolower(trim($provider));
        if ($provider === 'gatepay') {
            return 'gate';
        }

        return $provider;
    }
}