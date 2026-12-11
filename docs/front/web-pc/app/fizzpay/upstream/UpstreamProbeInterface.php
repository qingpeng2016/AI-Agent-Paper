<?php

declare(strict_types=1);

namespace app\fizzpay\upstream;

/**
 * 运营后台「上游 OpenAPI 联调」：按渠道供应商实现，与 Go application/openapi/upstream/{provider} 对应。
 */
interface UpstreamProbeInterface
{
    /** 供应商标识（小写），与 fizzpay_channel.provider 匹配，如 gate */
    public function provider(): string;

    /**
     * @return list<array{
     *     id: string,
     *     label: string,
     *     method: string,
     *     path: string,
     *     desc: string,
     *     fields: list<array{name: string, label: string, required: bool, placeholder?: string}>
     * }>
     */
    public function operations(): array;

    /**
     * @param array<string, mixed> $channel  channelForAdmin 行（含 secret、callback_url 等）
     * @param array<string, mixed> $params   表单参数
     *
     * @return array{ok: bool, operation: string, request: array, response: mixed, error?: string}
     */
    public function run(array $channel, string $operationId, array $params): array;

    /**
     * @param array<string, mixed> $channel
     * @param array<string, mixed> $params
     *
     * @return array{curl: string, effectiveParams: array<string, string>}
     */
    public function curlPreview(array $channel, string $operationId, array $params): array;
}