<?php

declare(strict_types=1);

namespace app\fizzpay\service;

/**
 * 27 个商户 OpenAPI 的请求字段说明、响应字段说明与响应示例（与 Go application/openapi 真实代码严格对齐）。
 */
final class SandboxApiSchema
{
    /**
     * @return array<string, array{
     *   request_fields?: list<array{name:string,in:string,type:string,required:bool,desc:string}>,
     *   response_content_type?: string,
     *   response_fields: list<array{name:string,type:string,desc:string}>,
     *   response_example: mixed
     * }>
     */
    /**
     * @param array{payin?:array<string,mixed>,payout?:array<string,mixed>}|null $routeContext
     */
    public static function all(string $currency = 'USDT', ?array $routeContext = null): array
    {
        $payinRoute = is_array($routeContext['payin'] ?? null) ? $routeContext['payin'] : [];
        $c = strtoupper(trim((string) ($payinRoute['currency'] ?? $currency))) ?: 'USDT';
        $flow = trim((string) ($payinRoute['flow'] ?? PaymentConfiguration::FLOW_PAYMENT_INFO));
        if ($flow === '') {
            $flow = PaymentConfiguration::FLOW_PAYMENT_INFO;
        }
        $amount = (int) ($payinRoute['amount'] ?? 100);
        if ($amount <= 0) {
            $amount = 100;
        }
        $isHosted = $flow === PaymentConfiguration::FLOW_HOSTED_CHECKOUT;
        $requiredPayerFields = is_array($payinRoute['payerFields'] ?? null) ? $payinRoute['payerFields'] : [];
        $requiredDocumentTypes = is_array($payinRoute['documentTypes'] ?? null) ? $payinRoute['documentTypes'] : [];
        $payerPolicyNote = '须先调用本接口确认 payerFields / documentTypes：由运营在「支付方式 + 上游渠道」配置的付款资料与证件类型合并（任一处勾选即要求）。创建收款单时通过 payerId 引用已建档付款人，或在 body 内联 payer 对象补齐缺失字段；documentTypes 非空时 payer.documentType 须为列表中的值之一。';
        $samplePayerBody = [];
        if ($requiredPayerFields !== [] || $requiredDocumentTypes !== []) {
            $samplePayerBody = ['merchantUserId' => 'user_10001'];
            if (in_array('name', $requiredPayerFields, true)) {
                $samplePayerBody['name'] = 'Zhang San';
            }
            if (in_array('email', $requiredPayerFields, true)) {
                $samplePayerBody['email'] = 'payer@example.com';
            }
            if (in_array('address', $requiredPayerFields, true)) {
                $samplePayerBody['address'] = 'São Paulo, BR';
            }
            if (in_array('document', $requiredPayerFields, true) || $requiredDocumentTypes !== []) {
                $samplePayerBody['documentType'] = $requiredDocumentTypes[0] ?? 'CPF';
                $samplePayerBody['documentNumber'] = '12345678901';
            }
        }
        // 沙盒默认创建后为待支付；真实上游联调由 Gate/mock 推进状态
        $statusExample = 'requires_action';
        $methodExample = $flow;

        $payinOrderFields = [
            ['name' => 'id', 'type' => 'string', 'desc' => '平台收款单号（FPIN-PI- + 18 位大写十六进制；兼容旧 PI-）'],
            ['name' => 'platformTradeNo', 'type' => 'string', 'desc' => '同 id'],
            ['name' => 'merchantOrderNo', 'type' => 'string', 'desc' => '商户订单号（商户自定义，与 merchantReference 相同）'],
            ['name' => 'merchantReference', 'type' => 'string', 'desc' => '商户侧唯一订单号'],
            ['name' => 'amount.value', 'type' => 'int64', 'desc' => '订单金额，面额（如 10 表示 10.00 USDT；JPY：100 = 100）'],
            ['name' => 'amount.currency', 'type' => 'string', 'desc' => '币种代码（如 USDT、USD、CNY、JPY 等）'],
            ['name' => 'status', 'type' => 'string', 'desc' => '订单状态：requires_confirmation / requires_action / processing / succeeded / payment_failed / canceled'],
            ['name' => 'method', 'type' => 'string', 'desc' => '内部支付方式标识（如 hosted_checkout / payment_info / gate_checkout）'],
            ['name' => 'captured', 'type' => 'int64', 'desc' => '已实际入账金额（面额）'],
            ['name' => 'refunded', 'type' => 'int64', 'desc' => '已累计退款金额（面额）'],
            ['name' => 'fee', 'type' => 'int64', 'desc' => '平台手续费（面额）'],
            ['name' => 'createdAt', 'type' => 'string', 'desc' => '创建时间（UTC RFC3339）'],
            ['name' => 'flow', 'type' => 'string?', 'desc' => '集成形态：hosted_checkout 或 payment_info（可选）'],
            ['name' => 'checkoutUrl', 'type' => 'string?', 'desc' => '托管收银台跳转链接（hosted_checkout 或扫码页返回）'],
            ['name' => 'qrContent', 'type' => 'string?', 'desc' => '二维码扫码原始内容（payment_info 扫码模式返回）'],
            ['name' => 'paymentInfo', 'type' => 'object?', 'desc' => '收款详情对象：type(address/qr)、chain、address、fullCurrType、qrContent、location、currency、amount、expiresAt'],
            ['name' => 'sessionId', 'type' => 'string?', 'desc' => '沙盒模拟收银台会话 Token（mock 渠道返回）'],
            ['name' => 'expiresAt', 'type' => 'string?', 'desc' => '收银台或收款信息过期时间（UTC RFC3339）'],
        ];

        $payoutFields = [
            ['name' => 'id', 'type' => 'string', 'desc' => '平台出款单号（FPIN-PO- + 18 位十六进制；兼容旧 PO-）'],
            ['name' => 'platformTradeNo', 'type' => 'string', 'desc' => '同 id'],
            ['name' => 'merchantOrderNo', 'type' => 'string', 'desc' => '商户侧出款单号'],
            ['name' => 'merchantReference', 'type' => 'string', 'desc' => '商户侧参考号（与 merchantOrderNo 一致）'],
            ['name' => 'amount.value', 'type' => 'int64', 'desc' => '出款金额（面额）'],
            ['name' => 'amount.currency', 'type' => 'string', 'desc' => '出款币种'],
            ['name' => 'fee', 'type' => 'int64', 'desc' => '出款手续费（面额）'],
            ['name' => 'status', 'type' => 'string', 'desc' => '出款状态：processing / succeeded / failed / returned'],
            ['name' => 'createdAt', 'type' => 'string', 'desc' => '创建时间（UTC RFC3339）'],
            ['name' => 'payoutType', 'type' => 'string?', 'desc' => '出款类型：onchain（链上提现）或 gate_uid（站内转账）'],
            ['name' => 'beneficiary', 'type' => 'object?', 'desc' => '收款方信息对象（type、chain、address、gateUid、name、memo 等）'],
            ['name' => 'txHash', 'type' => 'string?', 'desc' => '链上交易哈希（链上出款完成后返回）'],
        ];

        $payerFields = [
            ['name' => 'id', 'type' => 'string', 'desc' => '平台付款人编号（PY- 开头）'],
            ['name' => 'merchantUserId', 'type' => 'string', 'desc' => '商户侧用户唯一标识'],
            ['name' => 'name', 'type' => 'string', 'desc' => '付款人姓名'],
            ['name' => 'email', 'type' => 'string', 'desc' => '付款人邮箱'],
            ['name' => 'documentType', 'type' => 'string', 'desc' => '证件类型（如 CPF、CNPJ、RFC、CURP、NIT、CC、RUT、DNI；与 payment_capabilities.documentTypes 对齐）'],
            ['name' => 'documentNumber', 'type' => 'string', 'desc' => '证件号码'],
            ['name' => 'address', 'type' => 'string', 'desc' => '地址信息'],
            ['name' => 'metadata', 'type' => 'object?', 'desc' => '商户自定义扩展字段（JSON 对象，可选）'],
            ['name' => 'createdAt', 'type' => 'string', 'desc' => '创建时间（UTC RFC3339）'],
            ['name' => 'updatedAt', 'type' => 'string', 'desc' => '更新时间（UTC RFC3339）'],
        ];

        $disputeFields = [
            ['name' => 'id', 'type' => 'string', 'desc' => '渠道争议编号（provider_ref）'],
            ['name' => 'paymentIntentId', 'type' => 'string', 'desc' => '关联的平台收款单号（PI-...）'],
            ['name' => 'currency', 'type' => 'string', 'desc' => '币种代码'],
            ['name' => 'amount', 'type' => 'int64', 'desc' => '争议金额（面额）'],
            ['name' => 'fee', 'type' => 'int64', 'desc' => '争议手续费（面额）'],
            ['name' => 'reasonCode', 'type' => 'string', 'desc' => '争议原因代码（如 fraudulent / product_not_received）'],
            ['name' => 'status', 'type' => 'string', 'desc' => '争议状态：opened / evidence_submitted / won / lost / voided'],
            ['name' => 'evidenceDueBy', 'type' => 'string', 'desc' => '举证截止时间（UTC RFC3339）'],
            ['name' => 'createdAt', 'type' => 'string', 'desc' => '争议开启时间（UTC RFC3339）'],
        ];

        $statementSummaryFields = [
            ['name' => 'id', 'type' => 'int64', 'desc' => '对账单主键 ID（用于查询版本详情或导出 CSV）'],
            ['name' => 'version', 'type' => 'int', 'desc' => '同一周期与币种下的递增版本号（从 1 开始）'],
            ['name' => 'currency', 'type' => 'string', 'desc' => '币种代码'],
            ['name' => 'cycle', 'type' => 'string', 'desc' => '账单周期：DAILY / MONTHLY / CUSTOM'],
            ['name' => 'start', 'type' => 'string', 'desc' => '起始 UTC 日期（YYYY-MM-DD）'],
            ['name' => 'end', 'type' => 'string', 'desc' => '结束 UTC 日期（YYYY-MM-DD）'],
            ['name' => 'status', 'type' => 'string', 'desc' => '账单状态：PROVISIONAL（当日暂估）或 FINAL（已日切终版）'],
            ['name' => 'cutoff', 'type' => 'string', 'desc' => '快照截止时间（UTC，YYYY-MM-DD HH:MM:SS）'],
        ];

        $statementDetailFields = array_merge($statementSummaryFields, [
            ['name' => 'data.totals', 'type' => 'object', 'desc' => '按余额类别（available / frozen / receivable）汇总：opening、increase、decrease、closing、consistent'],
            ['name' => 'data.entries[]', 'type' => 'array', 'desc' => '周期内账本流水：reference、event、component、delta、before_amount、after_amount、created_at'],
            ['name' => 'data.references', 'type' => 'object', 'desc' => '按业务参考号汇总的可用余额净变动（map[reference]delta）'],
            ['name' => 'data.coverage', 'type' => 'string?', 'desc' => '覆盖说明（可选，通常为 null）'],
        ]);

        return [
            'platform_keys' => [
                'request_fields' => [],
                'response_fields' => [
                    ['name' => 'keys[]', 'type' => 'array', 'desc' => '当前有效的平台签名公钥列表'],
                    ['name' => 'keys[].keyId', 'type' => 'string', 'desc' => '公钥唯一 ID（公钥 PEM 的 SHA-256 十六进制），对应响应头 X-Finconnectx-Platform-Key-Id'],
                    ['name' => 'keys[].algorithm', 'type' => 'string', 'desc' => '签名算法，固定为 RS256（RSA-SHA256 PKCS#1 v1.5）'],
                    ['name' => 'keys[].publicKey', 'type' => 'string', 'desc' => 'PKIX PEM 格式 RSA 公钥，用于校验网关响应头 X-Finconnectx-Signature'],
                ],
                'response_example' => [
                    'keys' => [[
                        'keyId' => '9f86d081884c7d659a2feaa0c55ad015...',
                        'algorithm' => 'RS256',
                        'publicKey' => "-----BEGIN PUBLIC KEY-----\nMIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8A...\n-----END PUBLIC KEY-----\n",
                    ]],
                ],
            ],

            'payment_capabilities' => [
                'request_fields' => [
                    ['name' => 'currency', 'in' => 'query', 'type' => 'string', 'required' => false, 'desc' => '按币种过滤（如 USDT / USD）；与开单 amount.currency 一致时可得到该行形态的付款人要求'],
                    ['name' => 'country', 'in' => 'query', 'type' => 'string', 'required' => false, 'desc' => '按 ISO 两位国家代码过滤（如 US / BR）'],
                    ['name' => 'amount', 'in' => 'query', 'type' => 'int64', 'required' => false, 'desc' => '按金额（面额）过滤满足上下限的通道'],
                ],
                'response_fields' => [
                    ['name' => 'data[]', 'type' => 'array', 'desc' => '当前商户可用且可路由的收款集成形态列表。' . $payerPolicyNote],
                    ['name' => 'data[].flow', 'type' => 'string', 'desc' => '集成形态：hosted_checkout（托管收银台）或 payment_info（收款信息）'],
                    ['name' => 'data[].flowDefault', 'type' => 'bool?', 'desc' => '是否为默认集成形态'],
                    ['name' => 'data[].countries', 'type' => 'string[]?', 'desc' => '支持国家代码列表（为空表示不限）'],
                    ['name' => 'data[].currencies', 'type' => 'string[]?', 'desc' => '支持币种列表'],
                    ['name' => 'data[].amountMin', 'type' => 'int64?', 'desc' => '单笔最小金额（面额）'],
                    ['name' => 'data[].amountMax', 'type' => 'int64?', 'desc' => '单笔最大金额（面额；省略表示不限）'],
                    ['name' => 'data[].payerFields', 'type' => 'string[]', 'desc' => '须提供的付款人字段：name（姓名）、email（邮箱）、document（证件号）、address（地址）。始终返回；空数组 [] 表示当前路由下不强制付款人资料'],
                    ['name' => 'data[].documentTypes', 'type' => 'string[]', 'desc' => '须使用的证件类型（CPF、CNPJ、RFC、CURP、NIT、CC、RUT、DNI 等）。始终返回；非空时须提供 documentType / documentNumber，且类型须命中其一'],
                    ['name' => 'data[].fees[]', 'type' => 'array?', 'desc' => '按币种费率：currency、bps（万分比，100 = 1%）、fixed（固定费面额）、fixedCurrency'],
                ],
                'response_example' => [
                    'data' => [array_filter([
                        'flow' => $flow,
                        'flowDefault' => true,
                        'currencies' => [$c],
                        'amountMin' => $amount,
                        'payerFields' => $requiredPayerFields,
                        'documentTypes' => $requiredDocumentTypes,
                        'fees' => [['currency' => $c, 'bps' => 150, 'fixed' => 0]],
                    ], static fn ($v) => $v !== null)],
                ],
            ],

            'payment_orders_create' => [
                'request_fields' => [
                    ['name' => 'merchantReference', 'in' => 'body', 'type' => 'string', 'required' => true, 'desc' => '商户侧唯一订单号（1~64 字符，同凭证下不可重复）'],
                    ['name' => 'amount.value', 'in' => 'body', 'type' => 'int64', 'required' => true, 'desc' => '收款金额，面额（正数，如 10 表示 10.00 USDT）'],
                    ['name' => 'amount.currency', 'in' => 'body', 'type' => 'string', 'required' => true, 'desc' => '币种代码（如 USDT / USD / CNY）'],
                    ['name' => 'flow', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '集成形态：须为当前商户可路由的 hosted_checkout 或 payment_info（见 payment_capabilities）'],
                    ['name' => 'chain', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '链类型（如 TRX / ETH / BSC / POLYGON），flow=payment_info 时传入可获取链上收款地址'],
                    ['name' => 'fullCurrType', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '上游完整币链标识（如 USDT_TRX，可选）'],
                    ['name' => 'successUrl', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '支付成功后的前端回跳 URL'],
                    ['name' => 'cancelUrl', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '买家取消支付后的前端回跳 URL'],
                    ['name' => 'locale', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '收银台语言（如 zh-CN / en-US）'],
                    ['name' => 'goods', 'in' => 'body', 'type' => 'object', 'required' => false, 'desc' => '商品信息：{ goodsName, goodsDetail }'],
                    ['name' => 'country', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '付款国家 ISO 两位码（可选；影响渠道路由与能力查询）'],
                    ['name' => 'merchantUserId', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '商户侧用户 ID：须已通过 POST /v1/merchant_users/batch 导入 KYC；开单时仅传此项即可（按渠道要求校验档案字段）'],
                    ['name' => 'payerId', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '已创建的付款人档案编号（PY-...）。与 merchantUserId / payer 组合使用'],
                    ['name' => 'payer', 'in' => 'body', 'type' => 'object', 'required' => false, 'desc' => '内联付款人；字段是否必填取决于所选 flow 在 payment_capabilities 中返回的 payerFields / documentTypes（见上文说明）'],
                    ['name' => 'payer.merchantUserId', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '同 body.merchantUserId；须已导入商户用户 KYC 档案'],
                    ['name' => 'payer.name', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '付款人姓名（payerFields 含 name 时非空；否则 400 PAYER_FIELDS_REQUIRED）'],
                    ['name' => 'payer.email', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '付款人邮箱（payerFields 含 email 时非空；空字符串视为未填）'],
                    ['name' => 'payer.address', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '付款人地址（payerFields 含 address 时须提供）'],
                    ['name' => 'payer.documentType', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '证件类型（payerFields 含 document 或 documentTypes 非空时须提供，且须为 documentTypes 之一）'],
                    ['name' => 'payer.documentNumber', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '证件号码（要求证件时须提供）'],
                ],
                'response_fields' => $payinOrderFields,
                'response_example' => array_filter([
                    'id' => 'FPIN-PI-3A9F1C2B4D5E6F7A8B',
                    'merchantReference' => 'DBG-20261205001000',
                    'amount' => ['value' => $amount, 'currency' => $c],
                    'status' => $statusExample,
                    'method' => $methodExample,
                    'captured' => 0,
                    'refunded' => 0,
                    'fee' => 2,
                    'platformTradeNo' => 'FPIN-PI-3A9F1C2B4D5E6F7A8B',
                    'merchantOrderNo' => 'DBG-20261205001000',
                    'createdAt' => '2026-12-05T00:10:00Z',
                    'flow' => $flow,
                    'checkoutUrl' => $isHosted ? 'https://pay.gate.io/checkout/...' : null,
                    'paymentInfo' => $isHosted ? null : [
                        'type' => trim((string) ($payinRoute['chain'] ?? '')) !== '' ? 'address' : 'qr',
                        'chain' => (string) ($payinRoute['chain'] ?? ''),
                        'currency' => $c,
                        'amount' => number_format($amount / 100, 2, '.', ''),
                    ],
                    'expiresAt' => '2026-12-05T00:40:00Z',
                ], static fn ($v) => $v !== null),
            ],

            'payment_intents_list' => [
                'request_fields' => [
                    ['name' => 'limit', 'in' => 'query', 'type' => 'int', 'required' => false, 'desc' => '每页条数（1~100，默认 20）'],
                    ['name' => 'cursor', 'in' => 'query', 'type' => 'string', 'required' => false, 'desc' => '上一页返回的 nextCursor 分页游标'],
                    ['name' => 'status', 'in' => 'query', 'type' => 'string', 'required' => false, 'desc' => '按订单状态过滤（如 succeeded / requires_action / canceled）'],
                ],
                'response_fields' => [
                    ['name' => 'data[]', 'type' => 'array', 'desc' => '收款订单列表（每项含 platformTradeNo、merchantOrderNo、amount、status、method、captured、refunded、fee、createdAt）'],
                    ['name' => 'hasMore', 'type' => 'bool', 'desc' => '是否还有下一页数据'],
                    ['name' => 'nextCursor', 'type' => 'string?', 'desc' => '下一页游标（仅 hasMore=true 时返回）'],
                ],
                'response_example' => [
                    'data' => [[
                        'id' => 'FPIN-PI-3A9F1C2B4D5E6F7A8B',
                        'merchantReference' => 'DBG-20261205001000',
                        'amount' => ['value' => 100, 'currency' => $c],
                        'status' => 'succeeded',
                        'method' => 'hosted_checkout',
                        'captured' => 100,
                        'refunded' => 0,
                        'fee' => 2,
                        'createdAt' => '2026-12-05T00:10:00Z',
                    ]],
                    'hasMore' => false,
                ],
            ],

            'payment_intents_get' => [
                'request_fields' => [
                    ['name' => 'id', 'in' => 'path', 'type' => 'string', 'required' => true, 'desc' => '平台收款单号（FPIN-PI- + 18 位十六进制；兼容旧 PI-）；若未终态会自动同步最新状态'],
                ],
                'response_fields' => $payinOrderFields,
                'response_example' => [
                    'id' => 'FPIN-PI-3A9F1C2B4D5E6F7A8B',
                    'merchantReference' => 'DBG-20261205001000',
                    'amount' => ['value' => 100, 'currency' => $c],
                    'status' => 'succeeded',
                    'method' => 'hosted_checkout',
                    'captured' => 100,
                    'refunded' => 0,
                    'fee' => 2,
                    'createdAt' => '2026-12-05T00:10:00Z',
                ],
            ],

            'payment_intents_cancel' => [
                'request_fields' => [
                    ['name' => 'id', 'in' => 'path', 'type' => 'string', 'required' => true, 'desc' => '平台收款单号（PI-...）'],
                    ['name' => 'reason', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '取消原因说明（可选）'],
                ],
                'response_fields' => $payinOrderFields,
                'response_example' => [
                    'id' => 'FPIN-PI-3A9F1C2B4D5E6F7A8B',
                    'merchantReference' => 'DBG-20261205001000',
                    'amount' => ['value' => 100, 'currency' => $c],
                    'status' => 'canceled',
                    'method' => 'hosted_checkout',
                    'captured' => 0,
                    'refunded' => 0,
                    'fee' => 2,
                    'createdAt' => '2026-12-05T00:10:00Z',
                ],
            ],

            'payment_intents_payer' => [
                'request_fields' => [
                    ['name' => 'id', 'in' => 'path', 'type' => 'string', 'required' => true, 'desc' => '平台收款单号（PI-...）'],
                ],
                'response_fields' => [
                    ['name' => 'paymentIntentId', 'type' => 'string', 'desc' => '平台收款单号（PI-...）'],
                    ['name' => 'merchantReference', 'type' => 'string', 'desc' => '商户订单号'],
                    ['name' => 'payerId', 'type' => 'string?', 'desc' => '关联的付款人档案编号（PY-...，已绑定付款人时返回）'],
                    ['name' => 'merchantUserId', 'type' => 'string?', 'desc' => '商户侧用户 ID'],
                    ['name' => 'name', 'type' => 'string', 'desc' => '付款人姓名'],
                    ['name' => 'email', 'type' => 'string?', 'desc' => '付款人邮箱'],
                    ['name' => 'documentType', 'type' => 'string?', 'desc' => '证件类型'],
                    ['name' => 'documentLast4', 'type' => 'string?', 'desc' => '证件号后 4 位'],
                    ['name' => 'payer', 'type' => 'object?', 'desc' => '完整付款人档案对象（id / merchantUserId / name / email / documentType / documentNumber / address / metadata）'],
                    ['name' => 'hint', 'type' => 'string?', 'desc' => '未绑定付款人档案时返回的简要提示信息'],
                ],
                'response_example' => [
                    'paymentIntentId' => 'FPIN-PI-3A9F1C2B4D5E6F7A8B',
                    'merchantReference' => 'DBG-20261205001000',
                    'payerId' => 'PY-9A8B7C6D5E4F3A2B1C',
                    'merchantUserId' => 'player_10001',
                    'name' => 'Test Player',
                    'email' => 'player@example.com',
                ],
            ],

            'payment_intents_refunds_list' => [
                'request_fields' => [
                    ['name' => 'id', 'in' => 'path', 'type' => 'string', 'required' => true, 'desc' => '平台收款单号（PI-...）'],
                ],
                'response_fields' => [
                    ['name' => 'data[]', 'type' => 'array', 'desc' => '该收款单下的退款记录列表（最多 100 条）'],
                    ['name' => 'data[].id', 'type' => 'string', 'desc' => '平台退款单号（FPIN-RF-...；兼容旧 RF-）'],
                    ['name' => 'data[].platformRefundNo', 'type' => 'string', 'desc' => '同 id'],
                    ['name' => 'data[].amount', 'type' => 'int64', 'desc' => '退款金额（面额）'],
                    ['name' => 'data[].reason', 'type' => 'string', 'desc' => '退款原因'],
                    ['name' => 'data[].status', 'type' => 'string', 'desc' => '退款状态：processing / succeeded / failed'],
                    ['name' => 'data[].createdAt', 'type' => 'string', 'desc' => '退款创建时间（UTC）'],
                ],
                'response_example' => [
                    'data' => [[
                        'id' => 'FPIN-RF-1A2B3C4D5E6F7A8B',
                        'platformRefundNo' => 'FPIN-RF-1A2B3C4D5E6F7A8B',
                        'amount' => 100,
                        'reason' => 'customer_request',
                        'status' => 'succeeded',
                        'createdAt' => '2026-12-05T00:15:00Z',
                    ]],
                ],
            ],

            'payment_intents_refunds_create' => [
                'request_fields' => [
                    ['name' => 'id', 'in' => 'path', 'type' => 'string', 'required' => true, 'desc' => '平台收款单号（PI-...）'],
                    ['name' => 'reason', 'in' => 'body', 'type' => 'string', 'required' => true, 'desc' => '退款原因（1~120 字符）'],
                    ['name' => 'amount', 'in' => 'body', 'type' => 'int64', 'required' => false, 'desc' => '退款金额（面额）；省略则退剩余全部可退金额'],
                    ['name' => 'refundStyle', 'in' => 'body', 'type' => 'int', 'required' => false, 'desc' => 'Gate 退款方式（1 原路退 / 2 退到指定地址或 UID，可选）'],
                    ['name' => 'refundPayChannel', 'in' => 'body', 'type' => 'int', 'required' => false, 'desc' => 'Gate 退款通道（1 链上 / 2 Gate 账户，可选）'],
                    ['name' => 'refundToGateUid', 'in' => 'body', 'type' => 'int64', 'required' => false, 'desc' => '指定退款接收的 Gate UID（可选）'],
                    ['name' => 'refundAddress', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '指定退款接收的链上地址（可选）'],
                    ['name' => 'refundChain', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '指定退款链类型（如 TRX，可选）'],
                    ['name' => 'refundBearType', 'in' => 'body', 'type' => 'int', 'required' => false, 'desc' => '退款手续费承担方（1 商户 / 2 用户，可选）'],
                    ['name' => 'memo', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '链上地址 Memo/Tag（可选）'],
                ],
                'response_fields' => [
                    ['name' => 'id', 'type' => 'string', 'desc' => '平台退款单号（FPIN-RF-...）'],
                    ['name' => 'platformRefundNo', 'type' => 'string', 'desc' => '同 id'],
                    ['name' => 'tradeNo', 'type' => 'string', 'desc' => '原平台收款单号（FPIN-PI-...）'],
                    ['name' => 'platformTradeNo', 'type' => 'string', 'desc' => '同 tradeNo'],
                    ['name' => 'amount', 'type' => 'int64', 'desc' => '本次退款金额（面额）'],
                    ['name' => 'currency', 'type' => 'string', 'desc' => '退款币种'],
                    ['name' => 'status', 'type' => 'string', 'desc' => '退款状态：processing（上游处理中）或 succeeded（已完成）'],
                    ['name' => 'reason', 'type' => 'string', 'desc' => '退款原因'],
                ],
                'response_example' => [
                    'id' => 'FPIN-RF-1A2B3C4D5E6F7A8B',
                    'platformRefundNo' => 'FPIN-RF-1A2B3C4D5E6F7A8B',
                    'tradeNo' => 'FPIN-PI-3A9F1C2B4D5E6F7A8B',
                    'platformTradeNo' => 'FPIN-PI-3A9F1C2B4D5E6F7A8B',
                    'amount' => 100,
                    'currency' => $c,
                    'status' => 'succeeded',
                    'reason' => 'sandbox_debug_refund',
                ],
            ],

            'refunds_get' => [
                'request_fields' => [
                    ['name' => 'id', 'in' => 'path', 'type' => 'string', 'required' => true, 'desc' => '平台退款单号（FPIN-RF-...）；若处理中会自动同步状态'],
                ],
                'response_fields' => [
                    ['name' => 'id', 'type' => 'string', 'desc' => '平台退款单号（FPIN-RF-...）'],
                    ['name' => 'platformRefundNo', 'type' => 'string', 'desc' => '同 id'],
                    ['name' => 'paymentIntentId', 'type' => 'string', 'desc' => '原平台收款单号（FPIN-PI-...）'],
                    ['name' => 'tradeNo', 'type' => 'string', 'desc' => '原平台收款单号（与 paymentIntentId 一致）'],
                    ['name' => 'platformTradeNo', 'type' => 'string', 'desc' => '同 tradeNo'],
                    ['name' => 'amount', 'type' => 'int64', 'desc' => '退款金额（面额）'],
                    ['name' => 'currency', 'type' => 'string', 'desc' => '币种代码'],
                    ['name' => 'status', 'type' => 'string', 'desc' => '退款状态：processing / succeeded / failed'],
                    ['name' => 'reason', 'type' => 'string', 'desc' => '退款原因'],
                    ['name' => 'createdAt', 'type' => 'string', 'desc' => '创建时间（UTC RFC3339）'],
                ],
                'response_example' => [
                    'id' => 'FPIN-RF-1A2B3C4D5E6F7A8B',
                    'platformRefundNo' => 'FPIN-RF-1A2B3C4D5E6F7A8B',
                    'paymentIntentId' => 'FPIN-PI-3A9F1C2B4D5E6F7A8B',
                    'tradeNo' => 'FPIN-PI-3A9F1C2B4D5E6F7A8B',
                    'platformTradeNo' => 'FPIN-PI-3A9F1C2B4D5E6F7A8B',
                    'amount' => 100,
                    'currency' => $c,
                    'status' => 'succeeded',
                    'reason' => 'sandbox_debug_refund',
                    'createdAt' => '2026-12-05T00:15:00Z',
                ],
            ],

            'disputes_list' => [
                'request_fields' => [],
                'response_fields' => array_merge(
                    [['name' => 'data[]', 'type' => 'array', 'desc' => '争议记录列表（最多 50 条），每项字段如下：']],
                    array_map(static fn (array $f): array => ['name' => 'data[].' . $f['name'], 'type' => $f['type'], 'desc' => $f['desc']], $disputeFields)
                ),
                'response_example' => [
                    'data' => [[
                        'id' => 'DP-202612050001',
                        'paymentIntentId' => 'FPIN-PI-3A9F1C2B4D5E6F7A8B',
                        'currency' => $c,
                        'amount' => 100,
                        'fee' => 15,
                        'reasonCode' => 'fraudulent',
                        'status' => 'opened',
                        'evidenceDueBy' => '2026-12-12T00:00:00Z',
                        'createdAt' => '2026-12-05T00:20:00Z',
                    ]],
                ],
            ],

            'disputes_get' => [
                'request_fields' => [
                    ['name' => 'id', 'in' => 'path', 'type' => 'string', 'required' => true, 'desc' => '渠道争议编号（provider_ref）'],
                ],
                'response_fields' => $disputeFields,
                'response_example' => [
                    'id' => 'DP-202612050001',
                    'paymentIntentId' => 'FPIN-PI-3A9F1C2B4D5E6F7A8B',
                    'currency' => $c,
                    'amount' => 100,
                    'fee' => 15,
                    'reasonCode' => 'fraudulent',
                    'status' => 'opened',
                    'evidenceDueBy' => '2026-12-12T00:00:00Z',
                    'createdAt' => '2026-12-05T00:20:00Z',
                ],
            ],

            'disputes_accept' => [
                'request_fields' => [
                    ['name' => 'id', 'in' => 'path', 'type' => 'string', 'required' => true, 'desc' => '渠道争议编号（provider_ref）'],
                ],
                'response_fields' => [
                    ['name' => 'id', 'type' => 'string', 'desc' => '渠道争议编号'],
                    ['name' => 'status', 'type' => 'string', 'desc' => '更新后的争议状态，固定返回 lost'],
                ],
                'response_example' => [
                    'id' => 'DP-202612050001',
                    'status' => 'lost',
                ],
            ],

            'merchant_users_batch' => [
                'request_fields' => [
                    ['name' => 'users', 'in' => 'body', 'type' => 'array', 'required' => true, 'desc' => '商户用户 KYC 列表（最多 200 条/次）；存在则更新，不存在则创建'],
                    ['name' => 'users[].merchantUserId', 'in' => 'body', 'type' => 'string', 'required' => true, 'desc' => '商户侧用户唯一 ID（1~80 字符，店铺内唯一）'],
                    ['name' => 'users[].name', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '姓名'],
                    ['name' => 'users[].email', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '邮箱'],
                    ['name' => 'users[].phone', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '手机号'],
                    ['name' => 'users[].documentType', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '证件类型'],
                    ['name' => 'users[].documentNumber', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '证件号'],
                    ['name' => 'users[].address', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '地址'],
                    ['name' => 'users[].metadata', 'in' => 'body', 'type' => 'object', 'required' => false, 'desc' => '扩展 JSON'],
                ],
                'response_fields' => [
                    ['name' => 'created', 'type' => 'int', 'desc' => '本批新建条数'],
                    ['name' => 'updated', 'type' => 'int', 'desc' => '本批更新条数'],
                    ['name' => 'results[]', 'type' => 'array', 'desc' => '每条 merchantUserId 与 status（created/updated）'],
                ],
                'response_example' => [
                    'created' => 1,
                    'updated' => 0,
                    'results' => [
                        ['merchantUserId' => 'user_10001', 'status' => 'created'],
                    ],
                ],
            ],

            'merchant_users_list' => [
                'request_fields' => [
                    ['name' => 'merchantUserId', 'in' => 'query', 'type' => 'string', 'required' => false, 'desc' => '按商户用户 ID 筛选'],
                    ['name' => 'limit', 'in' => 'query', 'type' => 'int', 'required' => false, 'desc' => '每页条数（1~100，默认 20）'],
                    ['name' => 'cursor', 'in' => 'query', 'type' => 'string', 'required' => false, 'desc' => '分页游标'],
                ],
                'response_fields' => [
                    ['name' => 'data[]', 'type' => 'array', 'desc' => '商户用户 KYC 列表'],
                    ['name' => 'hasMore', 'type' => 'bool', 'desc' => '是否有下一页'],
                    ['name' => 'nextCursor', 'type' => 'string?', 'desc' => '下一页游标'],
                ],
                'response_example' => [
                    'data' => [[
                        'merchantUserId' => 'user_10001',
                        'name' => 'Test User',
                        'email' => 'user@example.com',
                        'phone' => '',
                        'documentType' => 'cpf',
                        'documentNumber' => '12345678901',
                        'address' => '',
                    ]],
                    'hasMore' => false,
                ],
            ],

            'merchant_users_get' => [
                'request_fields' => [
                    ['name' => 'merchantUserId', 'in' => 'path', 'type' => 'string', 'required' => true, 'desc' => '商户侧用户 ID（URL 路径）'],
                ],
                'response_fields' => [
                    ['name' => 'merchantUserId', 'type' => 'string', 'desc' => '商户侧用户 ID'],
                    ['name' => 'name', 'type' => 'string', 'desc' => '姓名'],
                    ['name' => 'email', 'type' => 'string', 'desc' => '邮箱'],
                    ['name' => 'phone', 'type' => 'string', 'desc' => '手机号'],
                    ['name' => 'documentType', 'type' => 'string', 'desc' => '证件类型'],
                    ['name' => 'documentNumber', 'type' => 'string', 'desc' => '证件号'],
                    ['name' => 'address', 'type' => 'string', 'desc' => '地址'],
                ],
                'response_example' => [
                    'merchantUserId' => 'user_10001',
                    'name' => 'Test User',
                    'email' => 'user@example.com',
                    'documentType' => 'cpf',
                    'documentNumber' => '12345678901',
                ],
            ],

            'payers_list' => [
                'request_fields' => [
                    ['name' => 'merchantUserId', 'in' => 'query', 'type' => 'string', 'required' => false, 'desc' => '按商户侧用户 ID 精确筛选'],
                    ['name' => 'limit', 'in' => 'query', 'type' => 'int', 'required' => false, 'desc' => '每页条数（1~100，默认 20）'],
                    ['name' => 'cursor', 'in' => 'query', 'type' => 'string', 'required' => false, 'desc' => '上一页返回的 nextCursor 游标'],
                ],
                'response_fields' => [
                    ['name' => 'data[]', 'type' => 'array', 'desc' => '付款人档案列表（每项含 id、merchantUserId、name、email、documentType、documentNumber、address、metadata、createdAt、updatedAt）'],
                    ['name' => 'hasMore', 'type' => 'bool', 'desc' => '是否还有下一页'],
                    ['name' => 'nextCursor', 'type' => 'string?', 'desc' => '下一页游标（仅 hasMore=true 时返回）'],
                ],
                'response_example' => [
                    'data' => [[
                        'id' => 'PY-9A8B7C6D5E4F3A2B1C',
                        'merchantUserId' => 'player_10001',
                        'name' => 'Test Player',
                        'email' => 'player@example.com',
                        'documentType' => '',
                        'documentNumber' => '',
                        'address' => '',
                        'createdAt' => '2026-12-05T00:05:00Z',
                        'updatedAt' => '2026-12-05T00:05:00Z',
                    ]],
                    'hasMore' => false,
                ],
            ],

            'payers_create' => [
                'request_fields' => [
                    ['name' => 'merchantUserId', 'in' => 'body', 'type' => 'string', 'required' => true, 'desc' => '商户侧用户 ID（1~80 字符，同凭证下唯一）'],
                    ['name' => 'name', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '付款人姓名'],
                    ['name' => 'email', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '付款人邮箱'],
                    ['name' => 'documentType', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '证件类型（CPF / CNPJ / RFC / CURP / NIT / CC / RUT / DNI 等；建议与 payment_capabilities.documentTypes 一致）'],
                    ['name' => 'documentNumber', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '证件号码（路由要求证件时建议预先建档，开单时传 payerId）'],
                    ['name' => 'address', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '地址'],
                    ['name' => 'metadata', 'in' => 'body', 'type' => 'object', 'required' => false, 'desc' => '自定义 JSON 扩展信息'],
                ],
                'response_fields' => $payerFields,
                'response_example' => [
                    'id' => 'PY-9A8B7C6D5E4F3A2B1C',
                    'merchantUserId' => 'player_10001',
                    'name' => 'Test Player',
                    'email' => 'player@example.com',
                    'documentType' => '',
                    'documentNumber' => '',
                    'address' => '',
                    'createdAt' => '2026-12-05T00:05:00Z',
                    'updatedAt' => '2026-12-05T00:05:00Z',
                ],
            ],

            'payers_get' => [
                'request_fields' => [
                    ['name' => 'id', 'in' => 'path', 'type' => 'string', 'required' => true, 'desc' => '平台付款人编号（PY-...）'],
                ],
                'response_fields' => $payerFields,
                'response_example' => [
                    'id' => 'PY-9A8B7C6D5E4F3A2B1C',
                    'merchantUserId' => 'player_10001',
                    'name' => 'Test Player',
                    'email' => 'player@example.com',
                    'documentType' => '',
                    'documentNumber' => '',
                    'address' => '',
                    'createdAt' => '2026-12-05T00:05:00Z',
                    'updatedAt' => '2026-12-05T00:05:00Z',
                ],
            ],

            'payers_patch' => [
                'request_fields' => [
                    ['name' => 'id', 'in' => 'path', 'type' => 'string', 'required' => true, 'desc' => '平台付款人编号（PY-...）'],
                    ['name' => 'name', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '新的付款人姓名'],
                    ['name' => 'email', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '新的付款人邮箱'],
                    ['name' => 'documentType', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '新的证件类型'],
                    ['name' => 'documentNumber', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '新的证件号码'],
                    ['name' => 'address', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '新的地址'],
                    ['name' => 'metadata', 'in' => 'body', 'type' => 'object', 'required' => false, 'desc' => '覆盖更新的扩展字段对象'],
                ],
                'response_fields' => $payerFields,
                'response_example' => [
                    'id' => 'PY-9A8B7C6D5E4F3A2B1C',
                    'merchantUserId' => 'player_10001',
                    'name' => 'Updated Player',
                    'email' => 'updated@example.com',
                    'documentType' => '',
                    'documentNumber' => '',
                    'address' => '',
                    'createdAt' => '2026-12-05T00:05:00Z',
                    'updatedAt' => '2026-12-05T00:08:00Z',
                ],
            ],

            'payouts_create' => [
                'request_fields' => [
                    ['name' => 'merchantOrderNo', 'in' => 'body', 'type' => 'string', 'required' => true, 'desc' => '商户侧唯一出款单号（也兼容传 merchantReference）'],
                    ['name' => 'amount.value', 'in' => 'body', 'type' => 'int64', 'required' => true, 'desc' => '出款金额（面额，正整数）'],
                    ['name' => 'amount.currency', 'in' => 'body', 'type' => 'string', 'required' => true, 'desc' => '出款币种（如 USDT）'],
                    ['name' => 'beneficiary.type', 'in' => 'body', 'type' => 'string', 'required' => true, 'desc' => '收款方式：onchain（链上提现）或 gate_uid（Gate 站内转账）'],
                    ['name' => 'beneficiary.chain', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '链类型（如 TRX / ETH / BSC / POLYGON），type=onchain 时必填'],
                    ['name' => 'beneficiary.address', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '目标链上地址，type=onchain 时必填'],
                    ['name' => 'beneficiary.gateUid', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '收款方 Gate UID，type=gate_uid 时必填'],
                    ['name' => 'beneficiary.name', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '收款方名称（可选）'],
                    ['name' => 'beneficiary.memo', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '链上地址 Memo/Tag（可选）'],
                    ['name' => 'description', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '出款备注说明（可选）'],
                ],
                'response_fields' => $payoutFields,
                'response_example' => [
                    'id' => 'PO-7F6E5D4C3B2A1908F7',
                    'merchantOrderNo' => 'PO-DBG-20261205001200',
                    'merchantReference' => 'PO-DBG-20261205001200',
                    'amount' => ['value' => 100, 'currency' => $c],
                    'fee' => 1,
                    'status' => 'processing',
                    'createdAt' => '2026-12-05T00:12:00Z',
                    'batchId' => 'BATCH-20261205001200',
                    'payoutType' => 'onchain',
                    'beneficiary' => [
                        'type' => 'onchain',
                        'chain' => 'TRX',
                        'address' => 'Txxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx',
                        'name' => 'Test Receiver',
                    ],
                ],
            ],

            'payouts_list' => [
                'request_fields' => [
                    ['name' => 'limit', 'in' => 'query', 'type' => 'int', 'required' => false, 'desc' => '每页条数（1~100，默认 20）'],
                    ['name' => 'cursor', 'in' => 'query', 'type' => 'string', 'required' => false, 'desc' => '上一页返回的 nextCursor 分页游标'],
                ],
                'response_fields' => [
                    ['name' => 'data[]', 'type' => 'array', 'desc' => '出款订单列表（每项字段同单笔出款详情）'],
                    ['name' => 'hasMore', 'type' => 'bool', 'desc' => '是否还有下一页'],
                    ['name' => 'nextCursor', 'type' => 'string?', 'desc' => '下一页游标（仅 hasMore=true 时返回）'],
                ],
                'response_example' => [
                    'data' => [[
                        'id' => 'PO-7F6E5D4C3B2A1908F7',
                        'merchantOrderNo' => 'PO-DBG-20261205001200',
                        'merchantReference' => 'PO-DBG-20261205001200',
                        'amount' => ['value' => 100, 'currency' => $c],
                        'fee' => 1,
                        'status' => 'succeeded',
                        'createdAt' => '2026-12-05T00:12:00Z',
                        'txHash' => '0x9a8b7c...',
                    ]],
                    'hasMore' => false,
                ],
            ],

            'payouts_get' => [
                'request_fields' => [
                    ['name' => 'id', 'in' => 'path', 'type' => 'string', 'required' => true, 'desc' => '平台出款单号（PO-...）；若处理中会自动同步上游状态'],
                ],
                'response_fields' => $payoutFields,
                'response_example' => [
                    'id' => 'PO-7F6E5D4C3B2A1908F7',
                    'merchantOrderNo' => 'PO-DBG-20261205001200',
                    'merchantReference' => 'PO-DBG-20261205001200',
                    'amount' => ['value' => 100, 'currency' => $c],
                    'fee' => 1,
                    'status' => 'succeeded',
                    'createdAt' => '2026-12-05T00:12:00Z',
                    'batchId' => 'BATCH-20261205001200',
                    'payoutType' => 'onchain',
                    'txHash' => '0x9a8b7c...',
                ],
            ],

            'payouts_beneficiary' => [
                'request_fields' => [
                    ['name' => 'id', 'in' => 'path', 'type' => 'string', 'required' => true, 'desc' => '平台出款单号（PO-...）'],
                ],
                'response_fields' => [
                    ['name' => 'payoutId', 'type' => 'string', 'desc' => '关联的平台出款单号（PO-...）'],
                    ['name' => 'type', 'type' => 'string?', 'desc' => '收款方式：onchain 或 gate_uid'],
                    ['name' => 'chain', 'type' => 'string?', 'desc' => '链类型（onchain 时返回）'],
                    ['name' => 'address', 'type' => 'string?', 'desc' => '链上地址（onchain 时返回）'],
                    ['name' => 'gateUid', 'type' => 'string?', 'desc' => 'Gate UID（gate_uid 时返回）'],
                    ['name' => 'name', 'type' => 'string?', 'desc' => '收款方名称'],
                    ['name' => 'hint', 'type' => 'string?', 'desc' => '脱敏提示（无完整 beneficiary 扩展时返回）'],
                ],
                'response_example' => [
                    'payoutId' => 'PO-7F6E5D4C3B2A1908F7',
                    'type' => 'onchain',
                    'chain' => 'TRX',
                    'address' => 'Txxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx',
                    'name' => 'Test Receiver',
                ],
            ],

            'statements_create' => [
                'request_fields' => [
                    ['name' => 'currency', 'in' => 'body', 'type' => 'string', 'required' => true, 'desc' => '币种代码（如 USDT / USD，最长 8 位）'],
                    ['name' => 'cycle', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '周期类型：DAILY / MONTHLY / CUSTOM（默认 CUSTOM）'],
                    ['name' => 'start', 'in' => 'body', 'type' => 'string', 'required' => true, 'desc' => '起始 UTC 日期（YYYY-MM-DD，不能晚于今天）'],
                    ['name' => 'end', 'in' => 'body', 'type' => 'string', 'required' => false, 'desc' => '结束 UTC 日期（YYYY-MM-DD，CUSTOM 必填，最大跨度 365 天）'],
                    ['name' => 'newVersion', 'in' => 'body', 'type' => 'bool', 'required' => false, 'desc' => '为 true 时强制生成新版本快照；默认 false 复用同状态最新快照'],
                ],
                'response_fields' => $statementDetailFields,
                'response_example' => [
                    'id' => 1,
                    'version' => 1,
                    'currency' => $c,
                    'cycle' => 'DAILY',
                    'start' => '2026-12-05',
                    'end' => '2026-12-05',
                    'status' => 'PROVISIONAL',
                    'cutoff' => '2026-12-05 00:30:00',
                    'data' => [
                        'totals' => [
                            'available' => ['opening' => 0, 'increase' => 98, 'decrease' => 0, 'closing' => 98, 'consistent' => true],
                        ],
                        'entries' => [[
                            'reference' => 'FPIN-PI-3A9F1C2B4D5E6F7A8B',
                            'event' => 'PAYMENT_CAPTURE',
                            'component' => 'available',
                            'delta' => 98,
                            'before_amount' => 0,
                            'after_amount' => 98,
                            'created_at' => '2026-12-05 00:10:05',
                        ]],
                        'references' => ['FPIN-PI-3A9F1C2B4D5E6F7A8B' => 98],
                        'coverage' => null,
                    ],
                ],
            ],

            'statements_list' => [
                'request_fields' => [],
                'response_fields' => array_merge(
                    [['name' => 'data[]', 'type' => 'array', 'desc' => '最近 50 条对账单摘要列表：']],
                    array_map(static fn (array $f): array => ['name' => 'data[].' . $f['name'], 'type' => $f['type'], 'desc' => $f['desc']], $statementSummaryFields)
                ),
                'response_example' => [
                    'data' => [[
                        'id' => 1,
                        'version' => 1,
                        'currency' => $c,
                        'cycle' => 'DAILY',
                        'start' => '2026-12-05',
                        'end' => '2026-12-05',
                        'status' => 'PROVISIONAL',
                        'cutoff' => '2026-12-05 00:30:00',
                    ]],
                ],
            ],

            'statements_by_currency' => [
                'request_fields' => [
                    ['name' => 'currency', 'in' => 'path', 'type' => 'string', 'required' => true, 'desc' => '币种代码（如 USDT / USD / CNY）'],
                ],
                'response_fields' => array_merge(
                    [['name' => 'data[]', 'type' => 'array', 'desc' => '指定币种下最近 100 条对账单摘要：']],
                    array_map(static fn (array $f): array => ['name' => 'data[].' . $f['name'], 'type' => $f['type'], 'desc' => $f['desc']], $statementSummaryFields)
                ),
                'response_example' => [
                    'data' => [[
                        'id' => 1,
                        'version' => 1,
                        'currency' => $c,
                        'cycle' => 'DAILY',
                        'start' => '2026-12-05',
                        'end' => '2026-12-05',
                        'status' => 'PROVISIONAL',
                        'cutoff' => '2026-12-05 00:30:00',
                    ]],
                ],
            ],

            'statements_version' => [
                'request_fields' => [
                    ['name' => 'id', 'in' => 'path', 'type' => 'int64', 'required' => true, 'desc' => '对账单 ID'],
                ],
                'response_fields' => $statementDetailFields,
                'response_example' => [
                    'id' => 1,
                    'version' => 1,
                    'currency' => $c,
                    'cycle' => 'DAILY',
                    'start' => '2026-12-05',
                    'end' => '2026-12-05',
                    'status' => 'PROVISIONAL',
                    'cutoff' => '2026-12-05 00:30:00',
                    'data' => [
                        'totals' => [
                            'available' => ['opening' => 0, 'increase' => 98, 'decrease' => 0, 'closing' => 98, 'consistent' => true],
                        ],
                        'entries' => [],
                        'references' => new \stdClass(),
                        'coverage' => null,
                    ],
                ],
            ],

            'statements_version_csv' => [
                'request_fields' => [
                    ['name' => 'id', 'in' => 'path', 'type' => 'int64', 'required' => true, 'desc' => '对账单 ID'],
                ],
                'response_content_type' => 'text/csv; charset=utf-8（带 UTF-8 BOM 及 Content-Disposition 附件头）',
                'response_fields' => [
                    ['name' => '第 1~2 行（账单头）', 'type' => 'CSV', 'desc' => '币种、账单版本、截止时间 UTC'],
                    ['name' => '第 3~5 行（余额汇总）', 'type' => 'CSV', 'desc' => '余额类别（可用/冻结/应收欠款）、期初面额、增加面额、减少面额、期末面额'],
                    ['name' => '第 9 行起（流水明细）', 'type' => 'CSV', 'desc' => '时间 UTC、业务参考号、余额类别、操作、变动前面额、变动面额、变动后面额'],
                ],
                'response_example' => "币种,账单版本,截止时间 UTC\n{$c},1,2026-12-05 00:30:00\n余额类别,期初面额,增加面额,减少面额,期末面额\n可用余额,0,98,0,98\n时间 UTC,业务参考号,余额类别,操作,变动前面额,变动面额,变动后面额\n2026-12-05 00:10:05,FPIN-PI-3A9F1C2B4D5E6F7A8B,available,PAYMENT_CAPTURE,0,98,98",
            ],
        ];
    }
}
