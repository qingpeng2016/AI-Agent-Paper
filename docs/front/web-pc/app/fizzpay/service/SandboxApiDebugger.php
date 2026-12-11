<?php

declare(strict_types=1);

namespace app\fizzpay\service;

use DomainException;

final class SandboxApiDebugger
{
    public const DEFAULT_BASE_URL = 'http://127.0.0.1:8886';

    public static function defaultBaseUrl(): string
    {
        $env = getenv('FIZZPAY_SANDBOX_API_BASE');
        if (is_string($env) && trim($env) !== '') {
            return rtrim(trim($env), '/');
        }

        return self::DEFAULT_BASE_URL;
    }

    /**
     * @param array{payin?:array<string,mixed>,payout?:array<string,mixed>}|null $routeContext 商户可路由渠道采样（PaymentConfiguration::routable*Defaults）
     *
     * @return list<array<string, mixed>>
     */
    public static function catalog(string $defaultCurrency = 'USDT', ?array $routeContext = null): array
    {
        $payinRoute = is_array($routeContext['payin'] ?? null) ? $routeContext['payin'] : [];
        $payoutRoute = is_array($routeContext['payout'] ?? null) ? $routeContext['payout'] : [];
        $currency = strtoupper(trim((string) ($payinRoute['currency'] ?? $defaultCurrency)));
        if ($currency === '' || !isset(Money::SYMBOLS[$currency])) {
            $currency = 'USDT';
        }
        $payinAmount = (int) ($payinRoute['amount'] ?? 100);
        if ($payinAmount <= 0) {
            $payinAmount = 100;
        }
        $payinFlow = trim((string) ($payinRoute['flow'] ?? PaymentConfiguration::FLOW_PAYMENT_INFO));
        $payinCountry = strtoupper(trim((string) ($payinRoute['country'] ?? '')));
        $payinChain = trim((string) ($payinRoute['chain'] ?? ''));
        $payoutCurrency = strtoupper(trim((string) ($payoutRoute['currency'] ?? $currency)));
        $payoutAmount = (int) ($payoutRoute['amount'] ?? $payinAmount);
        $payoutChain = trim((string) ($payoutRoute['chain'] ?? 'TRX'));
        $apiBase = self::defaultBaseUrl();
        $today = gmdate('Y-m-d');

        $items = [
            // 公开
            [
                'id' => 'platform_keys',
                'group' => 'public',
                'group_title' => '平台公钥（公开）',
                'scope' => 'public',
                'auth' => false,
                'method' => 'GET',
                'path' => '/v1/platform-keys',
                'title' => '获取平台 RSA 公钥',
                'impl' => 'public',
                'impl_label' => '公开',
                'description' => '无需商户凭证与签名；用于校验网关响应头 X-Finconnectx-Signature（沙盒环境默认使用 sandbox.conf.yaml 中的 signing_key_path 并自动生成，也可通过环境变量 FIZZPAY_API_SIGNING_KEY 覆盖）。',
                'path_params' => [],
                'query_params' => [],
                'default_body' => null,
            ],

            // 收款
            [
                'id' => 'payment_capabilities',
                'group' => 'payin',
                'group_title' => '收款（Pay-in）',
                'scope' => 'payin',
                'auth' => true,
                'method' => 'GET',
                'path' => '/v1/payment_capabilities',
                'title' => '查询已开通支付能力',
                'impl' => 'real',
                'impl_label' => '真实',
                'description' => '返回当前商户已开通且可路由的集成形态、币种、国家、金额区间、费率；每条 data[] 均含 payerFields、documentTypes（空数组表示不要求付款人；非空表示开单须传 payerId 或 payer）。二者由支付方式与上游渠道配置合并。创建收款单前请用与开单一致的 currency/country/amount 查询。',
                'path_params' => [],
                'query_params' => [
                    ['name' => 'currency', 'label' => '币种（可选）', 'placeholder' => $currency, 'default' => $currency],
                    ['name' => 'country', 'label' => '国家代码（可选）', 'placeholder' => 'US / BR / CN', 'default' => $payinCountry],
                    ['name' => 'amount', 'label' => '金额面额（可选）', 'placeholder' => (string) $payinAmount, 'default' => (string) $payinAmount],
                ],
                'default_body' => null,
            ],
            [
                'id' => 'payment_orders_create',
                'group' => 'payin',
                'group_title' => '收款（Pay-in）',
                'scope' => 'payin',
                'auth' => true,
                'method' => 'POST',
                'path' => '/v1/payment_orders',
                'title' => '创建收款单（托管收银台 / 收款信息）',
                'impl' => 'real',
                'impl_label' => '真实',
                'description' => '主收款接口：路由、计费并创建订单（PI-...）。若 payment_capabilities 对应当前 flow 返回 payerFields 或 documentTypes，须传 payerId 或内联 payer 补齐资料。默认 body 已按本商户路由能力采样。沙盒默认待支付；sandbox/complete 模拟成功。真实 Gate 联调请设 FIZZPAY_SANDBOX_INTEGRATION=1。',
                'path_params' => [],
                'query_params' => [],
                'default_body' => self::defaultPaymentOrderBody($payinRoute, $apiBase),
            ],
            [
                'id' => 'payment_intents_list',
                'group' => 'payin',
                'group_title' => '收款（Pay-in）',
                'scope' => 'payin',
                'auth' => true,
                'method' => 'GET',
                'path' => '/v1/payment_intents',
                'title' => '查询收款订单列表',
                'impl' => 'real',
                'impl_label' => '真实',
                'description' => '分页查询本凭证下的收款订单（支持 limit / cursor / status 过滤）。',
                'path_params' => [],
                'query_params' => [
                    ['name' => 'limit', 'label' => '每页条数', 'placeholder' => '20', 'default' => ''],
                    ['name' => 'cursor', 'label' => '分页游标', 'placeholder' => '', 'default' => ''],
                    ['name' => 'status', 'label' => '订单状态（可选）', 'placeholder' => 'succeeded / requires_confirmation / canceled', 'default' => ''],
                ],
                'default_body' => null,
            ],
            [
                'id' => 'payment_intents_get',
                'group' => 'payin',
                'group_title' => '收款（Pay-in）',
                'scope' => 'payin',
                'auth' => true,
                'method' => 'GET',
                'path' => '/v1/payment_intents/{id}',
                'title' => '查询单笔收款订单',
                'impl' => 'real',
                'impl_label' => '真实',
                'description' => '按平台收款单号（PI- 开头 18 位十六进制）查询订单最新状态与金额。',
                'path_params' => [
                    ['name' => 'id', 'label' => '收款单号 id', 'placeholder' => 'PI-XXXXXXXXXXXXXXXXXX'],
                ],
                'query_params' => [],
                'default_body' => null,
            ],
            [
                'id' => 'payment_intents_cancel',
                'group' => 'payin',
                'group_title' => '收款（Pay-in）',
                'scope' => 'payin',
                'auth' => true,
                'method' => 'POST',
                'path' => '/v1/payment_intents/{id}/cancel',
                'title' => '取消收款订单',
                'impl' => 'real',
                'impl_label' => '真实',
                'description' => '取消处于待确认 / 待操作 / 处理中的收款订单。',
                'path_params' => [
                    ['name' => 'id', 'label' => '收款单号 id', 'placeholder' => 'PI-XXXXXXXXXXXXXXXXXX'],
                ],
                'query_params' => [],
                'default_body' => new \stdClass(),
            ],
            [
                'id' => 'payment_intents_sandbox_complete',
                'group' => 'payin',
                'group_title' => '收款（Pay-in）',
                'scope' => 'payin',
                'auth' => true,
                'method' => 'POST',
                'path' => '/v1/payment_intents/{id}/sandbox/complete',
                'title' => '沙盒：模拟支付成功',
                'impl' => 'real',
                'impl_label' => '真实',
                'description' => '仅沙盒 OpenAPI，且订单须为沙盒模拟单（创建时未走真实上游）。对待支付订单：入账、状态 succeeded，并向 webhook_url 投递 payment_intent.succeeded。已成功且 Webhook 已送达则幂等返回 already_delivered。',
                'path_params' => [
                    ['name' => 'id', 'label' => '收款单号 id', 'placeholder' => 'PI-XXXXXXXXXXXXXXXXXX'],
                ],
                'query_params' => [],
                'default_body' => new \stdClass(),
            ],
            [
                'id' => 'payment_intents_payer',
                'group' => 'payin',
                'group_title' => '收款（Pay-in）',
                'scope' => 'payin',
                'auth' => true,
                'method' => 'GET',
                'path' => '/v1/payment_intents/{id}/payer',
                'title' => '查询订单付款人引用',
                'impl' => 'real',
                'impl_label' => '真实',
                'description' => '按收款单号查询关联的商户订单号等付款人侧引用信息。',
                'path_params' => [
                    ['name' => 'id', 'label' => '收款单号 id', 'placeholder' => 'PI-XXXXXXXXXXXXXXXXXX'],
                ],
                'query_params' => [],
                'default_body' => null,
            ],

            // 退款
            [
                'id' => 'payment_intents_refunds_list',
                'group' => 'refund',
                'group_title' => '退款（Refunds）',
                'scope' => 'payin',
                'auth' => true,
                'method' => 'GET',
                'path' => '/v1/payment_intents/{id}/refunds',
                'title' => '查询收款单退款列表',
                'impl' => 'real',
                'impl_label' => '真实',
                'description' => '查询指定收款单下的全部退款记录。',
                'path_params' => [
                    ['name' => 'id', 'label' => '收款单号 id', 'placeholder' => 'PI-XXXXXXXXXXXXXXXXXX'],
                ],
                'query_params' => [],
                'default_body' => null,
            ],
            [
                'id' => 'payment_intents_refunds_create',
                'group' => 'refund',
                'group_title' => '退款（Refunds）',
                'scope' => 'payin',
                'auth' => true,
                'method' => 'POST',
                'path' => '/v1/payment_intents/{id}/refunds',
                'title' => '发起退款',
                'impl' => 'real',
                'impl_label' => '真实',
                'description' => '对已入账（captured > 0）的收款单发起退款；amount 可省略或传部分金额（面额），reason 必填。沙盒模拟单（未走真实 Gate）在本地直接退款成功，不调上游；真实 Gate 单会走 Gate 退款接口。',
                'path_params' => [
                    ['name' => 'id', 'label' => '收款单号 id', 'placeholder' => 'PI-XXXXXXXXXXXXXXXXXX'],
                ],
                'query_params' => [],
                'default_body' => [
                    'amount' => 100,
                    'reason' => 'sandbox_debug_refund',
                ],
            ],
            [
                'id' => 'refunds_get',
                'group' => 'refund',
                'group_title' => '退款（Refunds）',
                'scope' => 'payin',
                'auth' => true,
                'method' => 'GET',
                'path' => '/v1/refunds/{id}',
                'title' => '查询单笔退款详情',
                'impl' => 'real',
                'impl_label' => '真实',
                'description' => '按退款单号（RF- 开头）查询退款状态与金额。',
                'path_params' => [
                    ['name' => 'id', 'label' => '退款单号 id', 'placeholder' => 'RF-XXXXXXXXXXXXXXXXXX'],
                ],
                'query_params' => [],
                'default_body' => null,
            ],

            // 争议
            [
                'id' => 'disputes_list',
                'group' => 'dispute',
                'group_title' => '争议（Disputes）',
                'scope' => 'payin',
                'auth' => true,
                'method' => 'GET',
                'path' => '/v1/disputes',
                'title' => '查询争议列表',
                'impl' => 'real',
                'impl_label' => '真实',
                'description' => '查询本商户下的争议列表（最多 50 条）。',
                'path_params' => [],
                'query_params' => [],
                'default_body' => null,
            ],
            [
                'id' => 'disputes_get',
                'group' => 'dispute',
                'group_title' => '争议（Disputes）',
                'scope' => 'payin',
                'auth' => true,
                'method' => 'GET',
                'path' => '/v1/disputes/{id}',
                'title' => '查询单笔争议详情',
                'impl' => 'real',
                'impl_label' => '真实',
                'description' => '按渠道争议编号（provider_ref）查询争议状态。',
                'path_params' => [
                    ['name' => 'id', 'label' => '争议编号 id', 'placeholder' => 'DP-...'],
                ],
                'query_params' => [],
                'default_body' => null,
            ],
            [
                'id' => 'disputes_accept',
                'group' => 'dispute',
                'group_title' => '争议（Disputes）',
                'scope' => 'payin',
                'auth' => true,
                'method' => 'POST',
                'path' => '/v1/disputes/{id}/accept',
                'title' => '接受争议（认损）',
                'impl' => 'real',
                'impl_label' => '真实',
                'description' => '接受指定争议，将争议状态置为 LOST。',
                'path_params' => [
                    ['name' => 'id', 'label' => '争议编号 id', 'placeholder' => 'DP-...'],
                ],
                'query_params' => [],
                'default_body' => new \stdClass(),
            ],

            // 商户用户 KYC（店铺维度，批量导入）
            [
                'id' => 'merchant_users_batch',
                'group' => 'merchant_user',
                'group_title' => '商户用户 KYC',
                'scope' => 'payin',
                'auth' => true,
                'method' => 'POST',
                'path' => '/v1/merchant_users/batch',
                'title' => '批量导入/更新用户 KYC',
                'impl' => 'real',
                'impl_label' => '真实',
                'description' => '按店铺维度 upsert 用户 KYC（最多 200 条/次）。收款下单可仅传 merchantUserId，平台按渠道要求校验档案。',
                'path_params' => [],
                'query_params' => [],
                'default_body' => [
                    'users' => [[
                        'merchantUserId' => 'user_' . gmdate('His'),
                        'name' => 'KYC User',
                        'email' => 'kyc@example.com',
                        'documentType' => 'cpf',
                        'documentNumber' => '12345678901',
                    ]],
                ],
            ],
            [
                'id' => 'merchant_users_list',
                'group' => 'merchant_user',
                'group_title' => '商户用户 KYC',
                'scope' => 'payin',
                'auth' => true,
                'method' => 'GET',
                'path' => '/v1/merchant_users',
                'title' => '查询商户用户 KYC 列表',
                'impl' => 'real',
                'impl_label' => '真实',
                'description' => '分页查询当前店铺已导入的商户用户 KYC。',
                'path_params' => [],
                'query_params' => [
                    ['name' => 'merchantUserId', 'label' => '商户用户 ID（可选）', 'placeholder' => 'user_10001', 'default' => ''],
                    ['name' => 'limit', 'label' => '每页条数', 'placeholder' => '20', 'default' => ''],
                    ['name' => 'cursor', 'label' => '分页游标', 'placeholder' => '', 'default' => ''],
                ],
                'default_body' => null,
            ],
            [
                'id' => 'merchant_users_get',
                'group' => 'merchant_user',
                'group_title' => '商户用户 KYC',
                'scope' => 'payin',
                'auth' => true,
                'method' => 'GET',
                'path' => '/v1/merchant_users/{merchantUserId}',
                'title' => '查询单个商户用户 KYC',
                'impl' => 'real',
                'impl_label' => '真实',
                'description' => '按商户侧用户 ID 查询 KYC 档案。',
                'path_params' => [
                    ['name' => 'merchantUserId', 'label' => '商户用户 ID', 'placeholder' => 'user_10001'],
                ],
                'query_params' => [],
                'default_body' => null,
            ],

            // 付款人档案（真实数据库 CRUD）
            [
                'id' => 'payers_list',
                'group' => 'payer',
                'group_title' => '付款人档案（Payers）',
                'scope' => 'payin',
                'auth' => true,
                'method' => 'GET',
                'path' => '/v1/payers',
                'title' => '查询付款人列表',
                'impl' => 'real',
                'impl_label' => '真实',
                'description' => '分页查询当前凭证下已落库的付款人档案列表（支持 merchantUserId / limit / cursor）。',
                'path_params' => [],
                'query_params' => [
                    ['name' => 'merchantUserId', 'label' => '商户用户 ID（可选）', 'placeholder' => 'player_10001', 'default' => ''],
                    ['name' => 'limit', 'label' => '每页条数', 'placeholder' => '20', 'default' => ''],
                    ['name' => 'cursor', 'label' => '分页游标', 'placeholder' => '', 'default' => ''],
                ],
                'default_body' => null,
            ],
            [
                'id' => 'payers_create',
                'group' => 'payer',
                'group_title' => '付款人档案（Payers）',
                'scope' => 'payin',
                'auth' => true,
                'method' => 'POST',
                'path' => '/v1/payers',
                'title' => '创建付款人档案',
                'impl' => 'real',
                'impl_label' => '真实',
                'description' => '创建付款人档案并落库（返回 PY-...）；收款下单时可传 payerId 或 merchantUserId 自动关联。',
                'path_params' => [],
                'query_params' => [],
                'default_body' => [
                    'merchantUserId' => 'player_' . gmdate('His'),
                    'name' => 'Test Player',
                    'email' => 'player@example.com',
                ],
            ],
            [
                'id' => 'payers_get',
                'group' => 'payer',
                'group_title' => '付款人档案（Payers）',
                'scope' => 'payin',
                'auth' => true,
                'method' => 'GET',
                'path' => '/v1/payers/{id}',
                'title' => '查询付款人详情',
                'impl' => 'real',
                'impl_label' => '真实',
                'description' => '按付款人编号（PY-...）查询付款人档案详情。',
                'path_params' => [
                    ['name' => 'id', 'label' => '付款人 ID', 'placeholder' => 'PY-XXXXXXXXXXXXXXXXXX'],
                ],
                'query_params' => [],
                'default_body' => null,
            ],
            [
                'id' => 'payers_patch',
                'group' => 'payer',
                'group_title' => '付款人档案（Payers）',
                'scope' => 'payin',
                'auth' => true,
                'method' => 'PATCH',
                'path' => '/v1/payers/{id}',
                'title' => '更新付款人档案',
                'impl' => 'real',
                'impl_label' => '真实',
                'description' => '部分更新付款人的姓名、邮箱、证件、地址或 metadata。',
                'path_params' => [
                    ['name' => 'id', 'label' => '付款人 ID', 'placeholder' => 'PY-XXXXXXXXXXXXXXXXXX'],
                ],
                'query_params' => [],
                'default_body' => [
                    'name' => 'Updated Player',
                    'email' => 'updated@example.com',
                ],
            ],

            // 出款（完整对接 Gate Pay 链上提现 / Gate UID 站内转账 / Mock）
            [
                'id' => 'payouts_create',
                'group' => 'payout',
                'group_title' => '出款（Payouts）',
                'scope' => 'payout',
                'auth' => true,
                'method' => 'POST',
                'path' => '/v1/payouts',
                'title' => '创建代付出款单',
                'impl' => 'real',
                'impl_label' => '真实',
                'description' => '校验并冻结商户可用余额。沙盒 OpenAPI 默认不调 Gate：自动模拟出款成功，并向凭证 webhook_url 投递 payout.processing、payout.succeeded。真实 Gate 联调请设 FIZZPAY_SANDBOX_INTEGRATION=1。链上需 chain+address；站内转账需 gateUid。',
                'path_params' => [],
                'query_params' => [],
                'default_body' => [
                    'merchantOrderNo' => 'PO-DBG-' . gmdate('YmdHis'),
                    'amount' => ['value' => $payoutAmount, 'currency' => $payoutCurrency],
                    'beneficiary' => [
                        'type' => 'onchain',
                        'chain' => $payoutChain !== '' ? $payoutChain : 'TRX',
                        'address' => 'Txxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx',
                        'name' => 'Test Receiver',
                    ],
                    'description' => 'Sandbox payout test',
                ],
            ],
            [
                'id' => 'payouts_list',
                'group' => 'payout',
                'group_title' => '出款（Payouts）',
                'scope' => 'payout',
                'auth' => true,
                'method' => 'GET',
                'path' => '/v1/payouts',
                'title' => '查询出款列表',
                'impl' => 'real',
                'impl_label' => '真实',
                'description' => '分页查询本凭证下的出款单（支持 limit / cursor）。',
                'path_params' => [],
                'query_params' => [
                    ['name' => 'limit', 'label' => '每页条数', 'placeholder' => '20', 'default' => ''],
                    ['name' => 'cursor', 'label' => '分页游标', 'placeholder' => '', 'default' => ''],
                ],
                'default_body' => null,
            ],
            [
                'id' => 'payouts_get',
                'group' => 'payout',
                'group_title' => '出款（Payouts）',
                'scope' => 'payout',
                'auth' => true,
                'method' => 'GET',
                'path' => '/v1/payouts/{id}',
                'title' => '查询单笔出款详情',
                'impl' => 'real',
                'impl_label' => '真实',
                'description' => '按出款单号查询出款状态、金额与手续费。',
                'path_params' => [
                    ['name' => 'id', 'label' => '出款单号 id', 'placeholder' => 'PO-...'],
                ],
                'query_params' => [],
                'default_body' => null,
            ],
            [
                'id' => 'payouts_beneficiary',
                'group' => 'payout',
                'group_title' => '出款（Payouts）',
                'scope' => 'payout',
                'auth' => true,
                'method' => 'GET',
                'path' => '/v1/payouts/{id}/beneficiary',
                'title' => '查询出款收款方信息',
                'impl' => 'real',
                'impl_label' => '真实',
                'description' => '按出款单号查询对应出款及收款方基础信息。',
                'path_params' => [
                    ['name' => 'id', 'label' => '出款单号 id', 'placeholder' => 'PO-...'],
                ],
                'query_params' => [],
                'default_body' => null,
            ],

            // 账单与核单
            [
                'id' => 'statements_create',
                'group' => 'statement',
                'group_title' => '账单与核单（Statements & Reconciliation）',
                'scope' => 'both',
                'auth' => true,
                'method' => 'POST',
                'path' => '/v1/statements',
                'title' => '生成对账单',
                'impl' => 'real',
                'impl_label' => '真实',
                'description' => '按币种、周期（DAILY / MONTHLY / CUSTOM）与 UTC 日期（YYYY-MM-DD）汇总账本流水生成对账单快照。需凭证同时勾选收款与出款。',
                'path_params' => [],
                'query_params' => [],
                'default_body' => [
                    'currency' => $currency,
                    'cycle' => 'DAILY',
                    'start' => $today,
                    'end' => $today,
                ],
            ],
            [
                'id' => 'statements_list',
                'group' => 'statement',
                'group_title' => '账单与核单（Statements & Reconciliation）',
                'scope' => 'both',
                'auth' => true,
                'method' => 'GET',
                'path' => '/v1/statements',
                'title' => '查询全部对账单列表',
                'impl' => 'real',
                'impl_label' => '真实',
                'description' => '查询当前商户最近 50 条对账单摘要。',
                'path_params' => [],
                'query_params' => [],
                'default_body' => null,
            ],
            [
                'id' => 'statements_by_currency',
                'group' => 'statement',
                'group_title' => '账单与核单（Statements & Reconciliation）',
                'scope' => 'both',
                'auth' => true,
                'method' => 'GET',
                'path' => '/v1/statements/{currency}',
                'title' => '按币种查询对账单',
                'impl' => 'real',
                'impl_label' => '真实',
                'description' => '按币种代码（如 USDT / USD / CNY）查询当前商户对账单列表。',
                'path_params' => [
                    ['name' => 'currency', 'label' => '币种代码', 'placeholder' => $currency],
                ],
                'query_params' => [],
                'default_body' => null,
            ],
            [
                'id' => 'statements_version',
                'group' => 'statement',
                'group_title' => '账单与核单（Statements & Reconciliation）',
                'scope' => 'both',
                'auth' => true,
                'method' => 'GET',
                'path' => '/v1/statements/version/{id}',
                'title' => '查询指定版本对账单',
                'impl' => 'real',
                'impl_label' => '真实',
                'description' => '按对账单 ID 查询该版本的期初期末汇总与流水明细快照。',
                'path_params' => [
                    ['name' => 'id', 'label' => '对账单 ID', 'placeholder' => '1'],
                ],
                'query_params' => [],
                'default_body' => null,
            ],
            [
                'id' => 'statements_version_csv',
                'group' => 'statement',
                'group_title' => '账单与核单（Statements & Reconciliation）',
                'scope' => 'both',
                'auth' => true,
                'method' => 'GET',
                'path' => '/v1/statements/version/{id}/csv',
                'title' => '导出指定版本对账单 CSV',
                'impl' => 'real',
                'impl_label' => '真实',
                'description' => '导出 UTF-8 BOM CSV 格式对账单，包含余额汇总与全量账本明细。',
                'path_params' => [
                    ['name' => 'id', 'label' => '对账单 ID', 'placeholder' => '1'],
                ],
                'query_params' => [],
                'default_body' => null,
            ],
        ];

        $schemas = SandboxApiSchema::all($currency, $routeContext);
        foreach ($items as &$ep) {
            $meta = $schemas[(string) $ep['id']] ?? null;
            if (is_array($meta)) {
                $ep['request_fields'] = $meta['request_fields'] ?? [];
                $ep['response_content_type'] = $meta['response_content_type'] ?? 'application/json; charset=utf-8';
                $ep['response_fields'] = $meta['response_fields'] ?? [];
                $ep['response_example'] = $meta['response_example'] ?? null;
            }
        }
        unset($ep);

        return $items;
    }

    /**
     * 按当前凭证业务范围过滤并按分组返回接口列表。
     *
     * @return list<array{key:string,title:string,items:list<array<string,mixed>>}>
     */
    /**
     * @param array{payin?:array<string,mixed>,payout?:array<string,mixed>}|null $routeContext
     */
    public static function groupedForCredential(bool $payin, bool $payout, string $defaultCurrency = 'USDT', ?array $routeContext = null): array
    {
        $groups = [];
        foreach (self::catalog($defaultCurrency, $routeContext) as $ep) {
            if (!self::scopeMatches((string) $ep['scope'], $payin, $payout)) {
                continue;
            }
            $gKey = (string) $ep['group'];
            if (!isset($groups[$gKey])) {
                $groups[$gKey] = [
                    'key' => $gKey,
                    'title' => (string) $ep['group_title'],
                    'items' => [],
                ];
            }
            $groups[$gKey]['items'][] = $ep;
        }

        return array_values($groups);
    }

    public static function scopeMatches(string $scope, bool $payin, bool $payout): bool
    {
        return match ($scope) {
            'public' => true,
            'payin' => $payin,
            'payout' => $payout,
            'both' => $payin && $payout,
            default => false,
        };
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * @param array<string, mixed> $payinRoute PaymentConfiguration::routablePayinDefaults 采样
     */
    private static function defaultPaymentOrderBody(array $payinRoute, string $apiBase): array
    {
        $flow = trim((string) ($payinRoute['flow'] ?? ''));
        if ($flow === '') {
            $flow = PaymentConfiguration::FLOW_PAYMENT_INFO;
        }
        $currency = strtoupper(trim((string) ($payinRoute['currency'] ?? 'USDT'))) ?: 'USDT';
        $amount = (int) ($payinRoute['amount'] ?? 100);
        if ($amount <= 0) {
            $amount = 100;
        }
        $country = strtoupper(trim((string) ($payinRoute['country'] ?? '')));
        $chain = trim((string) ($payinRoute['chain'] ?? ''));
        $body = [
            'merchantReference' => 'DBG-' . gmdate('YmdHis'),
            'flow' => $flow,
            'amount' => ['value' => $amount, 'currency' => $currency],
            'goods' => [
                'goodsName' => 'Sandbox Test Order',
                'goodsDetail' => 'FizzPay local debug',
            ],
        ];
        if ($country !== '') {
            $body['country'] = $country;
        }
        if ($flow === PaymentConfiguration::FLOW_HOSTED_CHECKOUT) {
            $base = rtrim($apiBase, '/');
            $body['successUrl'] = $base . '/api/v1/test?result=success';
            $body['cancelUrl'] = $base . '/api/v1/test?result=cancel';
            $body['locale'] = 'zh-CN';
        }
        if ($flow === PaymentConfiguration::FLOW_PAYMENT_INFO && $chain !== '') {
            $body['chain'] = $chain;
        }
        $payerFields = is_array($payinRoute['payerFields'] ?? null) ? $payinRoute['payerFields'] : [];
        $documentTypes = is_array($payinRoute['documentTypes'] ?? null) ? $payinRoute['documentTypes'] : [];
        if ($payerFields !== [] || $documentTypes !== []) {
            $payer = ['merchantUserId' => 'user_' . gmdate('His')];
            if (in_array('name', $payerFields, true)) {
                $payer['name'] = 'Zhang San';
            }
            if (in_array('email', $payerFields, true)) {
                $payer['email'] = 'payer@example.com';
            }
            if (in_array('address', $payerFields, true)) {
                $payer['address'] = 'São Paulo, BR';
            }
            if (in_array('document', $payerFields, true) || $documentTypes !== []) {
                $payer['documentType'] = $documentTypes[0] ?? 'CPF';
                $payer['documentNumber'] = '12345678901';
            }
            $body['payer'] = $payer;
        }

        return $body;
    }

    /**
     * 签名、加密（如有）并向沙盒 Go 网关发出真实 HTTP 请求。
     * 密钥仅用于本次内存计算，绝不写入数据库、会话或日志。
     *
     * @return array<string, mixed>
     */
    public static function execute(
        array $input,
        string $merchantNo,
        string $keyId,
        bool $credPayin,
        bool $credPayout
    ): array {
        $endpointId = trim((string) ($input['endpoint_id'] ?? ''));
        $endpoint = null;
        foreach (self::catalog() as $ep) {
            if ($ep['id'] === $endpointId) {
                $endpoint = $ep;
                break;
            }
        }
        if ($endpoint === null) {
            throw new DomainException('未知接口或该接口尚未在 Go 网关实现');
        }
        if (!self::scopeMatches((string) $endpoint['scope'], $credPayin, $credPayout)) {
            throw new DomainException('当前凭证业务范围不包含此接口');
        }

        [$targetPrefix, $baseNormalized] = self::parseBaseUrl((string) ($input['base_url'] ?? ''));
        $method = strtoupper((string) $endpoint['method']);
        $pathTemplate = (string) $endpoint['path'];

        $pathParams = is_array($input['path_params'] ?? null) ? $input['path_params'] : [];
        $resolvedPath = $pathTemplate;
        foreach ($endpoint['path_params'] as $paramDef) {
            $pName = (string) $paramDef['name'];
            $pVal = trim((string) ($pathParams[$pName] ?? ''));
            if ($pVal === '') {
                throw new DomainException('请填写路径参数：' . (string) $paramDef['label']);
            }
            if (preg_match('/[\/\s?#\\\\]/', $pVal) === 1 || str_contains($pVal, '..')) {
                throw new DomainException('路径参数格式非法：' . $pName);
            }
            $resolvedPath = str_replace('{' . $pName . '}', rawurlencode($pVal), $resolvedPath);
        }

        // Go normalizePath 始终把 /fizzpay/v1/... 还原为 /v1/...，故签名路径永远是 /v1/...（不含 query）
        $signPath = $resolvedPath;
        $fullUrl = $targetPrefix . $resolvedPath;

        $queryParams = is_array($input['query_params'] ?? null) ? $input['query_params'] : [];
        $queryFiltered = [];
        foreach ($endpoint['query_params'] as $qDef) {
            $qName = (string) $qDef['name'];
            $qVal = trim((string) ($queryParams[$qName] ?? ''));
            if ($qVal !== '') {
                $queryFiltered[$qName] = $qVal;
            }
        }
        if ($queryFiltered !== []) {
            $fullUrl .= '?' . http_build_query($queryFiltered);
        }

        $bodyMode = (string) ($input['body_mode'] ?? 'aes');
        if (!in_array($bodyMode, ['aes', 'json'], true)) {
            $bodyMode = 'aes';
        }

        $sendHeaders = [];
        $displayHeaders = [];
        $rawBody = '';
        $canonical = null;
        $bodyPreview = '';

        if ($method !== 'GET') {
            $plainText = trim((string) ($input['body'] ?? ''));
            if ($plainText === '') {
                $plainText = '{}';
            }
            $decoded = json_decode($plainText, true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
                throw new DomainException('请求正文须为合法 JSON 对象：' . json_last_error_msg());
            }
            // 保持紧凑或用户输入的标准 JSON（若为空数组在 PHP 会编成 []，空对象需保持 {}）
            $canonicalJson = $plainText;
            if ($bodyMode === 'aes') {
                $aesBytes = self::decodeAesKey((string) ($input['aes_key'] ?? ''));
                $iv = random_bytes(12);
                $tag = '';
                $cipher = openssl_encrypt($canonicalJson, 'aes-256-gcm', $aesBytes, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
                if ($cipher === false || strlen($tag) !== 16) {
                    throw new DomainException('AES-256-GCM 加密失败');
                }
                $rawBody = base64_encode($iv . $cipher . $tag);
                $sendHeaders[] = 'Content-Type: text/plain; charset=utf-8';
                $displayHeaders['Content-Type'] = 'text/plain; charset=utf-8';
                $bodyPreview = $rawBody;
            } else {
                $rawBody = $canonicalJson;
                $sendHeaders[] = 'Content-Type: application/json';
                $displayHeaders['Content-Type'] = 'application/json';
                $bodyPreview = $rawBody;
            }
        }

        if (!empty($endpoint['auth'])) {
            if ($keyId === '') {
                throw new DomainException('当前凭证没有 ACTIVE 状态的 Key ID，请先到「API 凭证」页检查');
            }
            $rsaPem = trim((string) ($input['rsa_private'] ?? ''));
            if ($rsaPem === '') {
                throw new DomainException('请先在页面顶部粘贴商户 RSA 私钥（PEM）');
            }
            $privKey = openssl_pkey_get_private($rsaPem);
            if ($privKey === false) {
                throw new DomainException('RSA 私钥解析失败，请确认粘贴了完整 PEM（含 BEGIN/END 头尾）');
            }
            $details = openssl_pkey_get_details($privKey);
            if (!$details || ($details['type'] ?? -1) !== OPENSSL_KEYTYPE_RSA || ($details['bits'] ?? 0) < 2048) {
                throw new DomainException('仅支持至少 2048 位的 RSA 私钥');
            }

            $timestamp = (string) time();
            $nonce = bin2hex(random_bytes(16));
            $idempotency = '';
            if ($method !== 'GET') {
                $idempotency = trim((string) ($input['idempotency_key'] ?? ''));
                if ($idempotency === '') {
                    $idempotency = 'dbg-' . bin2hex(random_bytes(8));
                }
                if (preg_match('/^[a-zA-Z0-9_.:-]{1,80}$/', $idempotency) !== 1) {
                    throw new DomainException('Idempotency-Key 仅允许字母、数字及 _ . : -，长度 1~80');
                }
            }

            $bodyHash = hash('sha256', $rawBody);
            $canonical = implode("\n", [
                $method,
                $signPath,
                $merchantNo,
                $keyId,
                $timestamp,
                strtolower($nonce),
                $idempotency,
                $bodyHash,
            ]);

            $signatureBin = '';
            if (!openssl_sign($canonical, $signatureBin, $privKey, OPENSSL_ALGO_SHA256)) {
                throw new DomainException('RSA-SHA256 签名计算失败');
            }
            $signatureB64 = base64_encode($signatureBin);

            $authHeaders = [
                'X-Finconnectx-Merchant-No' => $merchantNo,
                'X-Finconnectx-Key-Id' => $keyId,
                'X-Finconnectx-Timestamp' => $timestamp,
                'X-Finconnectx-Nonce' => $nonce,
                'X-Finconnectx-Signature' => $signatureB64,
            ];
            if ($idempotency !== '') {
                $authHeaders['Idempotency-Key'] = $idempotency;
            }
            foreach ($authHeaders as $hName => $hVal) {
                $sendHeaders[] = $hName . ': ' . $hVal;
                $displayHeaders[$hName] = $hVal;
            }
        }

        $respHeaders = [];
        $ch = curl_init($fullUrl);
        if ($ch === false) {
            throw new DomainException('初始化 cURL 失败');
        }
        $opts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $sendHeaders,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$respHeaders): int {
                $len = strlen($headerLine);
                $parts = explode(':', $headerLine, 2);
                if (count($parts) === 2) {
                    $name = trim($parts[0]);
                    $val = trim($parts[1]);
                    if ($name !== '') {
                        $respHeaders[$name] = $val;
                    }
                }

                return $len;
            },
        ];
        if ($method !== 'GET') {
            $opts[CURLOPT_POSTFIELDS] = $rawBody;
        }
        curl_setopt_array($ch, $opts);

        $started = microtime(true);
        $responseBody = curl_exec($ch);
        $durationMs = (int) round((microtime(true) - $started) * 1000);
        $curlErrNo = curl_errno($ch);
        $curlErr = curl_error($ch);
        $httpStatus = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($responseBody === false || $curlErrNo !== 0) {
            return [
                'ok' => false,
                'error' => '请求沙盒网关失败（' . $curlErr . '），请确认 Go 服务已启动在 ' . $baseNormalized,
                'httpStatus' => 0,
                'durationMs' => $durationMs,
                'request' => [
                    'method' => $method,
                    'url' => $fullUrl,
                    'signPath' => $signPath,
                    'headers' => $displayHeaders,
                    'bodyMode' => $method === 'GET' ? 'none' : $bodyMode,
                    'rawBody' => $bodyPreview,
                    'canonical' => $canonical,
                ],
                'response' => null,
            ];
        }

        $parsedJson = null;
        if (is_string($responseBody) && trim($responseBody) !== '') {
            $tmp = json_decode($responseBody, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $parsedJson = $tmp;
            }
        }

        return [
            'ok' => $httpStatus >= 200 && $httpStatus < 300,
            'error' => '',
            'httpStatus' => $httpStatus,
            'durationMs' => $durationMs,
            'request' => [
                'method' => $method,
                'url' => $fullUrl,
                'signPath' => $signPath,
                'headers' => $displayHeaders,
                'bodyMode' => $method === 'GET' ? 'none' : $bodyMode,
                'rawBody' => $bodyPreview,
                'canonical' => $canonical,
            ],
            'response' => [
                'headers' => $respHeaders,
                'rawBody' => (string) $responseBody,
                'json' => $parsedJson,
            ],
        ];
    }

    /**
     * @return array{0: string, 1: string} [targetPrefixWithoutV1, displayBase]
     */
    private static function parseBaseUrl(string $raw): array
    {
        $url = trim($raw);
        if ($url === '') {
            $url = self::defaultBaseUrl();
        }
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']) || isset($parts['query'])) {
            throw new DomainException('请输入有效的沙盒服务地址，例如 http://127.0.0.1:8886');
        }
        if ($host === '169.254.169.254' || $host === 'metadata.google.internal') {
            throw new DomainException('不允许访问该地址');
        }

        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        $path = rtrim((string) ($parts['path'] ?? ''), '/');
        if ($path === '/v1') {
            $path = '';
        } elseif (str_ends_with($path, '/v1')) {
            $path = substr($path, 0, -3);
        }

        $prefix = $scheme . '://' . $host . $port . $path;

        return [$prefix, rtrim($url, '/')];
    }

    private static function decodeAesKey(string $raw): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            throw new DomainException('当前凭证缺少有效的 ACTIVE AES 密钥，请在「API 凭证」确认（或切换为「沙盒明文 JSON」）');
        }
        $decoded = base64_decode($trimmed, true);
        if ($decoded !== false && strlen($decoded) === 32) {
            return $decoded;
        }
        if (preg_match('/^[0-9a-fA-F]{64}$/', $trimmed) === 1) {
            $bin = hex2bin($trimmed);
            if ($bin !== false && strlen($bin) === 32) {
                return $bin;
            }
        }
        throw new DomainException('AES 密钥格式无效：应为 32 字节密钥的 Base64（44 位，创建凭证时下发的原样值）或 64 位 Hex');
    }
}
