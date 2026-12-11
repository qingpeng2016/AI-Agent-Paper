<?php

declare(strict_types=1);

namespace app\fizzpay\service;

use DomainException;

/** 商户后台代发 OpenAPI（沙盒 Go 网关），签名密钥仅内存使用。 */
final class MerchantOpenApi
{
    /**
     * @return array{credential_id:int,key_id:string,aes_key:string,payin:bool,payout:bool}
     */
    public static function resolvePayinCredential(Team $team, int $shop): array
    {
        $row = $team->one(
            "SELECT c.id AS credential_id, c.payin, c.payout, k.key_id, k.encrypted_aes
             FROM fizzpay_credential c
             JOIN fizzpay_key_version k ON k.credential_id = c.id AND k.state = 'ACTIVE'
             WHERE c.shop_id = ? AND c.state = 'ACTIVE' AND c.payin = 1
             ORDER BY c.id ASC, k.id DESC
             LIMIT 1",
            [$shop]
        );
        Team::check((bool) $row && trim((string) ($row['key_id'] ?? '')) !== '', '请先在「开发 → API 凭证」创建并启用收款凭证');
        $aes = Identity::decrypt((string) $row['encrypted_aes']);
        Team::check($aes !== '', '当前凭证缺少有效的 AES 密钥');

        return [
            'credential_id' => (int) $row['credential_id'],
            'key_id' => (string) $row['key_id'],
            'aes_key' => $aes,
            'payin' => !empty($row['payin']),
            'payout' => !empty($row['payout']),
        ];
    }

    public static function merchantRsaPrivatePem(): string
    {
        $pem = getenv('FIZZPAY_MERCHANT_RSA_PEM');
        if (is_string($pem) && trim($pem) !== '') {
            return trim($pem);
        }
        $path = getenv('FIZZPAY_MERCHANT_RSA_PATH');
        if (!is_string($path) || $path === '') {
            $path = dirname(__DIR__, 2) . '/runtime/fizzpay/merchant-deposit-signing.pem';
        }
        if (is_file($path)) {
            $contents = file_get_contents($path);
            Team::check(is_string($contents) && trim($contents) !== '', 'RSA 私钥文件为空');
            return trim($contents);
        }
        throw new DomainException('请配置商户 RSA 私钥（环境变量 FIZZPAY_MERCHANT_RSA_PEM 或文件 runtime/fizzpay/merchant-deposit-signing.pem），须与 API 凭证中的公钥配对');
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    public static function createPaymentOrder(Team $team, int $shop, array $body, string $idempotencyKey): array
    {
        $shopRow = $team->one('SELECT code FROM team_shop WHERE id=?', [$shop]);
        Team::check((bool) $shopRow, '未找到商户');
        $merchantNo = (string) $shopRow['code'];
        $cred = self::resolvePayinCredential($team, $shop);
        $rsa = self::merchantRsaPrivatePem();

        $result = SandboxApiDebugger::execute([
            'endpoint_id' => 'payment_orders_create',
            'base_url' => SandboxApiDebugger::defaultBaseUrl(),
            'body_mode' => 'json',
            'body' => json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'aes_key' => $cred['aes_key'],
            'rsa_private' => $rsa,
            'idempotency_key' => $idempotencyKey,
        ], $merchantNo, $cred['key_id'], $cred['payin'], $cred['payout']);

        if (empty($result['ok'])) {
            $msg = trim((string) ($result['error'] ?? ''));
            if ($msg === '' && is_array($result['response']['json'] ?? null)) {
                $msg = (string) (($result['response']['json']['error'] ?? $result['response']['json']['message'] ?? '') ?: '创建付款单失败');
            }
            if ($msg === '') {
                $msg = '创建付款单失败（HTTP ' . (int) ($result['httpStatus'] ?? 0) . '）';
            }
            throw new DomainException($msg);
        }
        $json = $result['response']['json'] ?? null;
        Team::check(is_array($json), '付款单响应无效');

        return $json;
    }
}