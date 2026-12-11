<?php

declare(strict_types=1);

namespace app\fizzpay\service;

final class PaymentConfiguration
{
    public const FLOW_DEV_MOCK = 'dev_mock';
    public const FLOW_HOSTED_CHECKOUT = 'hosted_checkout';
    public const FLOW_PAYMENT_INFO = 'payment_info';
    public const FLOWS = [
        self::FLOW_DEV_MOCK => '开发模拟',
        self::FLOW_HOSTED_CHECKOUT => '托管收银台',
        self::FLOW_PAYMENT_INFO => '收款信息',
    ];

    /** @var array<string, string> 历史 flow 代码 → 现用代码 */
    public const LEGACY_FLOW_MAP = [
        'hosted_redirect' => self::FLOW_HOSTED_CHECKOUT,
        'qr_payment' => self::FLOW_PAYMENT_INFO,
        'onchain_transfer' => self::FLOW_PAYMENT_INFO,
    ];

    /** 与上游对接的集成形态（不含联调环境 dev_mock） */
    public static function integrationFlows(): array
    {
        $flows = self::FLOWS;
        unset($flows[self::FLOW_DEV_MOCK]);

        return $flows;
    }

    public static function flowLabel(string $code): string
    {
        $code = self::normalizeFlowCode($code);

        return self::FLOWS[$code] ?? $code;
    }

    public static function normalizeFlowCode(string $code): string
    {
        $code = trim($code);

        return self::LEGACY_FLOW_MAP[$code] ?? $code;
    }

    /**
     * @param list<string> $flows
     * @return list<string>
     */
    public static function normalizeFlowCodes(array $flows): array
    {
        $out = [];
        foreach ($flows as $flow) {
            $flow = self::normalizeFlowCode((string) $flow);
            if ($flow === '' || $flow === self::FLOW_DEV_MOCK) {
                continue;
            }
            if (!in_array($flow, $out, true)) {
                $out[] = $flow;
            }
        }

        return $out;
    }

    /**
     * 商户视角：每种对外集成形态一行（同支付方式多形态时拆开）。
     *
     * @param list<array> $methods
     * @return list<array{method: array, flow: string, flow_default: bool}>
     */
    public static function merchantMethodFlowRows(array $methods): array
    {
        $rows = [];
        foreach ($methods as $method) {
            $flows = json_decode($method['flows'] ?? '[]', true) ?: [];
            $flows = array_values(array_filter($flows, static fn ($flow): bool => (string) $flow !== self::FLOW_DEV_MOCK));
            if ($flows === []) {
                continue;
            }
            $default = (string) ($method['default_flow'] ?? '');
            foreach ($flows as $flow) {
                $flow = (string) $flow;
                $rows[] = [
                    'method' => $method,
                    'flow' => $flow,
                    'flow_default' => $default !== '' && $flow === $default,
                ];
            }
        }

        return $rows;
    }

    /** 商户门户 / 托管收银台是否展示（仅「开发模拟」、无真实集成形态的不展示） */
    public static function merchantPresentableMethod(array $method): bool
    {
        $flows = json_decode($method['flows'] ?? '[]', true) ?: [];
        foreach ($flows as $flow) {
            if ((string) $flow !== self::FLOW_DEV_MOCK) {
                return true;
            }
        }

        return false;
    }

    public static function methodKindLabel(string $kind): string
    {
        return strtoupper($kind) === 'PAYOUT' ? '付款' : '收款';
    }

    /** @param array{kind?:string,name?:string} $method */
    public static function methodDisplayLabel(array $method): string
    {
        return self::methodKindLabel((string) ($method['kind'] ?? 'PAYIN')) . ' · ' . (string) ($method['name'] ?? '');
    }

    /** @param array{name?:string,code?:string} $channel */
    public static function channelDisplayLabel(array $channel, string $genericLabel = '通用'): string
    {
        $name = trim((string) ($channel['name'] ?? ''));
        if ($name !== '') {
            return $name;
        }
        $code = trim((string) ($channel['code'] ?? ''));

        return $code !== '' ? $code : $genericLabel;
    }
    public const COUNTRIES = ['CN'=>'中国','US'=>'美国','BR'=>'巴西','MX'=>'墨西哥','GB'=>'英国','HK'=>'香港','SG'=>'新加坡','JP'=>'日本','AU'=>'澳大利亚','DE'=>'德国','FR'=>'法国','CO'=>'哥伦比亚','CL'=>'智利','AR'=>'阿根廷'];

    /** @var list<string> */
    public const PAYER_FIELD_KEYS = ['name', 'email', 'document', 'address'];

    /** @var list<string> */
    public const DOCUMENT_TYPES = ['CPF', 'CNPJ', 'RFC', 'CURP', 'NIT', 'CC', 'RUT', 'DNI'];

    /** @return array<string, string> */
    public static function payerFieldChoices(): array
    {
        return ['name' => '姓名', 'email' => '邮箱', 'document' => '证件号', 'address' => '地址'];
    }

    /** @return array<string, string> */
    public static function documentTypeChoices(): array
    {
        return array_combine(self::DOCUMENT_TYPES, self::DOCUMENT_TYPES);
    }

    /**
     * 合并付款资料/证件类型约束：任一层级勾选即视为要求（取并集）。
     *
     * @param list<list<string>> $lists
     *
     * @return list<string>
     */
    public static function mergeRequirementLists(array ...$lists): array
    {
        $merged = [];
        foreach ($lists as $list) {
            foreach ($list as $item) {
                $item = (string) $item;
                if ($item !== '' && !in_array($item, $merged, true)) {
                    $merged[] = $item;
                }
            }
        }
        sort($merged);

        return $merged;
    }

    /**
     * @return array{0: list<string>, 1: list<string>}
     */
    public static function parsePayerPolicyInput(array $data): array
    {
        $fields = self::list($data['fields'] ?? [], self::PAYER_FIELD_KEYS);
        $documents = self::list($data['documents'] ?? [], self::DOCUMENT_TYPES);
        Team::check(!$documents || in_array('document', $fields, true), '配置证件类型前须要求证件号');

        return [$fields, $documents];
    }

    /**
     * @param list<string> $fields
     * @param list<string> $documents
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    public static function finalizePayerPolicy(array $fields, array $documents): array
    {
        $fields = self::mergeRequirementLists($fields);
        $documents = self::mergeRequirementLists($documents);
        if ($documents !== [] && !in_array('document', $fields, true)) {
            $fields[] = 'document';
        }
        sort($fields);

        return [$fields, $documents];
    }

    public function __construct(private Team $db) {}

    public function methods(): array
    {
        return $this->db->rows('SELECT * FROM fizzpay_payment_method ORDER BY kind,sort_order,id');
    }

    public function categories(): array
    {
        return $this->db->rows('SELECT c.*,(SELECT COUNT(*) FROM fizzpay_payment_method m WHERE m.category=c.code) AS used FROM fizzpay_method_category c ORDER BY sort_order,code');
    }

    public function saveCategory(array $data, ?string $previous = null): void
    {
        $code = self::code($data, 'code', 40);
        $name = self::text($data, 'name', 80);
        $description = self::text($data, 'description', 255, false);
        $sort = self::integer($data, 'sort_order', 0, 100000);
        $previous = $previous !== null && $previous !== '' ? self::code(['code' => $previous], 'code', 40) : '';
        $selfCode = $previous !== '' ? $previous : $code;
        Team::check(!(bool) $this->db->one('SELECT code FROM fizzpay_method_category WHERE name=? AND code<>?', [$name, $selfCode]), '分组名称已存在');
        if ($previous !== '') {
            Team::check((bool) $this->db->one('SELECT code FROM fizzpay_method_category WHERE code=?', [$previous]), '原分组不存在');
            if ($previous !== $code) {
                Team::check(!$this->db->one('SELECT code FROM fizzpay_method_category WHERE code=?', [$code]), '分组代码已存在');
                $this->db->rows('UPDATE fizzpay_payment_method SET category=? WHERE category=?', [$code, $previous]);
                $this->db->rows('UPDATE fizzpay_method_category SET code=?,name=?,description=?,sort_order=? WHERE code=?', [$code, $name, $description, $sort, $previous]);
            } else {
                $this->db->rows('UPDATE fizzpay_method_category SET name=?,description=?,sort_order=? WHERE code=?', [$name, $description, $sort, $code]);
            }
        } else {
            Team::check(!$this->db->one('SELECT code FROM fizzpay_method_category WHERE code=?', [$code]), '分组代码已存在');
            $this->db->rows('INSERT INTO fizzpay_method_category(code,name,description,sort_order) VALUES(?,?,?,?)', [$code, $name, $description, $sort]);
        }
    }

    public function deleteCategory(string $code): void
    {
        $code = self::code(['code' => $code], 'code', 40);
        $used = (int) ($this->db->one('SELECT COUNT(*) AS c FROM fizzpay_payment_method WHERE category=?', [$code])['c'] ?? 0);
        Team::check($used === 0, '仍有支付方式使用该分组，无法删除');
        $this->db->rows('DELETE FROM fizzpay_method_category WHERE code=?', [$code]);
    }

    public function saveMethod(int $id, array $data): void
    {
        $kind = self::text($data, 'kind', 8);
        $code = self::code($data, 'code', 40);
        $name = self::text($data, 'name');
        $flowKeys = array_merge(array_keys(self::FLOWS), array_keys(self::LEGACY_FLOW_MAP));
        $flows = array_values(array_unique(array_map(
            static fn (string $flow): string => self::normalizeFlowCode($flow),
            self::list($data['flows'] ?? [], $flowKeys)
        )));
        $default = self::normalizeFlowCode(self::text($data, 'default_flow', 32));
        Team::check(in_array($kind, ['PAYIN','PAYOUT'], true) && in_array($default, $flows, true), '默认流程须属于所选支持流程');
        if ($code === 'mock') {
            Team::check($flows === [self::FLOW_DEV_MOCK] && $default === self::FLOW_DEV_MOCK, '内置「模拟支付」仅使用开发模拟流程');
        } else {
            Team::check(!in_array(self::FLOW_DEV_MOCK, $flows, true) && $default !== self::FLOW_DEV_MOCK, '开发模拟是联调环境而非对接形态。请勾选对接形态，并在上游渠道配置相同 flow');
            Team::check($flows !== [], '请至少勾选一种集成形态');
        }
        $category = self::text($data, 'category', 40);
        Team::check((bool) $this->db->one('SELECT code FROM fizzpay_method_category WHERE code=?', [$category]), '请选择已定义的支付分组');
        $countries = self::codes($data['countries'] ?? [], 2);
        $currencies = self::codes($data['currencies'] ?? [], 3);
        [$fields, $documents] = self::parsePayerPolicyInput($data);
        $sort = self::integer($data, 'sort_order', 0, 100000);
        Team::check(!(bool) $this->db->one('SELECT id FROM fizzpay_payment_method WHERE name=? AND id<>?', [$name, $id]), '支付方式名称已存在');
        $values = [$name, self::json($flows), $default, $category, self::json($countries), self::json($currencies), self::json($fields), self::json($documents), 1, $sort];
        if ($id) {
            $existing = $this->db->one('SELECT code,kind FROM fizzpay_payment_method WHERE id=?', [$id]);
            Team::check($existing && $existing['code'] === $code && $existing['kind'] === $kind, '方式代码和业务类型创建后不能修改');
            $this->db->rows('UPDATE fizzpay_payment_method SET name=?,flows=?,default_flow=?,category=?,countries=?,currencies=?,required_fields=?,documents=?,refundable=?,sort_order=? WHERE id=?', [...$values, $id]);
        } else {
            Team::check(!$this->db->one('SELECT id FROM fizzpay_payment_method WHERE kind=? AND code=?', [$kind,$code]), '支付方式代码已存在');
            $this->db->rows('INSERT INTO fizzpay_payment_method(name,flows,default_flow,category,countries,currencies,required_fields,documents,refundable,sort_order,kind,code) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)', [...$values,$kind,$code]);
        }
    }

    public function toggleMethod(int $id, bool $active): void
    {
        $this->db->rows('UPDATE fizzpay_payment_method SET active=? WHERE id=?', [(int) $active,$id]);
    }

    public function upstreamAdapters(bool $activeOnly = true): array
    {
        $sql = 'SELECT id,code,display_name,provider_family,kind,runtimes,capabilities,credential_profile,state,sort_order FROM fizzpay_upstream_adapter';
        if ($activeOnly) {
            $sql .= " WHERE state='ACTIVE'";
        }
        $sql .= ' ORDER BY sort_order,id';

        return $this->db->rows($sql);
    }

    /** 运营创建渠道时可绑定的真实上游（不含 internal.mock；沙盒由 Go 环境变量控制）。 */
    public function channelSelectableUpstreamAdapters(): array
    {
        return $this->db->rows(
            "SELECT id,code,display_name,provider_family,kind,credential_profile
             FROM fizzpay_upstream_adapter
             WHERE state='ACTIVE' AND credential_profile <> 'none'
             ORDER BY sort_order,id"
        );
    }

    public function upstreamAdapter(int $id): array
    {
        $row = $this->db->one('SELECT id,code,display_name,provider_family,kind,runtimes,capabilities,credential_profile,state FROM fizzpay_upstream_adapter WHERE id=?', [$id]);

        return $row ?: [];
    }

    public function channels(): array
    {
        return $this->db->rows(
            'SELECT c.id,c.code,c.name,c.provider,c.upstream_adapter_id,c.state,c.allocation,c.priority,c.weight,c.public_client,c.secret_tail,c.api_base_url,c.upstream_env,
                    COALESCE(a.display_name, c.provider) AS adapter_label, a.code AS adapter_code
             FROM fizzpay_channel c
             LEFT JOIN fizzpay_upstream_adapter a ON a.id = c.upstream_adapter_id
             ORDER BY c.priority,c.id'
        );
    }

    /** 运营详情：解密凭证明文供编辑回显（仅受权后台） */
    public function channelForAdmin(int $id): array
    {
        $row = $this->db->one(
            'SELECT c.id,c.code,c.name,c.provider,c.upstream_adapter_id,c.state,c.allocation,c.priority,c.weight,c.public_client,c.secret_tail,c.api_base_url,c.upstream_env,c.encrypted_secret,c.encrypted_signing,c.required_fields,c.documents,
                    a.code AS adapter_code, a.display_name AS adapter_display_name, a.provider_family AS adapter_family, a.credential_profile
             FROM fizzpay_channel c
             LEFT JOIN fizzpay_upstream_adapter a ON a.id = c.upstream_adapter_id
             WHERE c.id=?',
            [$id]
        );
        if (!$row) {
            return [];
        }
        $row['secret'] = '';
        $row['signing'] = '';
        $row['credential_unreadable'] = false;
        if (!empty($row['encrypted_secret'])) {
            try {
                $row['secret'] = Identity::decrypt($row['encrypted_secret']);
            } catch (\Throwable) {
                $row['secret'] = '';
                $row['credential_unreadable'] = true;
            }
        }
        if (!empty($row['encrypted_signing'])) {
            try {
                $row['signing'] = Identity::decrypt($row['encrypted_signing']);
            } catch (\Throwable) {
                $row['signing'] = '';
                $row['credential_unreadable'] = true;
            }
        }
        unset($row['encrypted_secret'], $row['encrypted_signing']);
        $adapterFamily = strtolower(trim((string) ($row['adapter_family'] ?? '')));
        $provider = strtolower(trim((string) ($row['provider'] ?? '')));
        if ($adapterFamily !== '') {
            $provider = $adapterFamily;
        }
        $credentialProfile = (string) ($row['credential_profile'] ?? '');
        if ($provider !== '' && $provider !== 'mock' && $credentialProfile !== 'none') {
            $plat = $this->upstreamPlatform($provider);
            $row['callback_url'] = (string) ($plat['callback_url'] ?? '');
            $env = trim((string) ($row['upstream_env'] ?? ''));
            if ($env === '') {
                $row['upstream_env'] = (string) ($plat['upstream_env'] ?? 'sandbox');
                $env = (string) $row['upstream_env'];
            }
            $channelBase = trim((string) ($row['api_base_url'] ?? ''));
            $platBase = trim((string) ($plat['api_base_url'] ?? ''));
            $row['api_base_url'] = \app\fizzpay\upstream\gate\GateHttpClient::resolveBaseUrl(
                $channelBase !== '' ? $channelBase : $platBase,
                $env,
            );
        } else {
            $row['callback_url'] = '';
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array{ok: bool, operation: string, request: array, response: mixed, error?: string}
     */
    public function runChannelUpstreamProbe(int $channelId, string $operation, array $params): array
    {
        Team::check($channelId > 0, '请选择渠道');
        $channel = $this->channelForAdmin($channelId);
        Team::check($channel !== [], '渠道不存在');
        $adapterCode = trim((string) ($channel['adapter_code'] ?? ''));
        if ($adapterCode === '') {
            $adapterCode = \app\fizzpay\upstream\UpstreamProbeRegistry::adapterCodeFromProvider((string) ($channel['provider'] ?? ''));
        }
        Team::check(\app\fizzpay\upstream\UpstreamProbeRegistry::supportsAdapter($adapterCode), '该上游接入暂未开放 OpenAPI 联调');
        if (trim((string) ($channel['public_client'] ?? '')) === '' || trim((string) ($channel['secret'] ?? '')) === '') {
            Team::check(false, '请先在「渠道详情」保存 Client ID 与 Payment API Secret');
        }

        return \app\fizzpay\upstream\UpstreamProbeRegistry::runAdapter($adapterCode, $channel, trim($operation), $params);
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array{curl: string, effectiveParams: array<string, string>}
     */
    public function previewChannelUpstreamProbeCurl(int $channelId, string $operation, array $params): array
    {
        Team::check($channelId > 0, '请选择渠道');
        $channel = $this->channelForAdmin($channelId);
        Team::check($channel !== [], '渠道不存在');
        $adapterCode = trim((string) ($channel['adapter_code'] ?? ''));
        if ($adapterCode === '') {
            $adapterCode = \app\fizzpay\upstream\UpstreamProbeRegistry::adapterCodeFromProvider((string) ($channel['provider'] ?? ''));
        }
        Team::check(\app\fizzpay\upstream\UpstreamProbeRegistry::supportsAdapter($adapterCode), '该上游接入暂未开放 OpenAPI 联调');
        if (trim((string) ($channel['public_client'] ?? '')) === '' || trim((string) ($channel['secret'] ?? '')) === '') {
            Team::check(false, '请先在「渠道详情」保存 Client ID 与 Payment API Secret');
        }

        return \app\fizzpay\upstream\UpstreamProbeRegistry::curlPreviewAdapter($adapterCode, $channel, trim($operation), $params);
    }

    public function upstreamPlatform(string $provider): array
    {
        $row = $this->db->one('SELECT provider,api_base_url,upstream_env,callback_url FROM fizzpay_upstream_platform WHERE provider=?', [$provider]);
        if (!$row) {
            $defaultBase = $provider === 'bkpay'
                ? \app\fizzpay\upstream\bkpay\BkPayHttpClient::BASE_URL_PRODUCTION
                : \app\fizzpay\upstream\gate\GateHttpClient::BASE_URL_SANDBOX;
            $defaultEnv = $provider === 'bkpay' ? 'production' : 'sandbox';

            return [
                'provider' => $provider,
                'api_base_url' => $defaultBase,
                'upstream_env' => $defaultEnv,
                'callback_url' => '',
            ];
        }
        if ($provider === 'bkpay') {
            $row['api_base_url'] = \app\fizzpay\upstream\bkpay\BkPayHttpClient::resolveBaseUrl(
                (string) ($row['api_base_url'] ?? ''),
                (string) ($row['upstream_env'] ?? 'production'),
            );
        } else {
            $row['api_base_url'] = \app\fizzpay\upstream\gate\GateHttpClient::resolveBaseUrl(
                (string) ($row['api_base_url'] ?? ''),
                (string) ($row['upstream_env'] ?? 'sandbox'),
            );
        }

        return $row;
    }

    public function saveUpstreamPlatform(string $provider, array $data): void
    {
        $provider = strtolower(trim($provider));
        Team::check($provider !== '', '请指定上游类型');
        $base = self::text($data, 'api_base_url', 255, false);
        $env = strtolower(self::text($data, 'upstream_env', 16, false));
        if ($env === '') {
            $env = 'sandbox';
        }
        Team::check(in_array($env, ['sandbox', 'production'], true), '上游环境须为 sandbox 或 production');
        $callback = self::text($data, 'callback_url', 500, false);
        if ($base === '') {
            $base = $provider === 'bkpay'
                ? \app\fizzpay\upstream\bkpay\BkPayHttpClient::BASE_URL_PRODUCTION
                : \app\fizzpay\upstream\gate\GateHttpClient::defaultBaseUrlForEnv($env);
        } elseif ($provider === 'bkpay') {
            $base = \app\fizzpay\upstream\bkpay\BkPayHttpClient::resolveBaseUrl($base, $env);
        } else {
            $base = \app\fizzpay\upstream\gate\GateHttpClient::resolveBaseUrl($base, $env);
        }
        $this->db->rows(
            'INSERT INTO fizzpay_upstream_platform (provider,api_base_url,upstream_env,callback_url) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE api_base_url=VALUES(api_base_url),upstream_env=VALUES(upstream_env),callback_url=VALUES(callback_url)',
            [$provider, $base, $env, $callback]
        );
    }

    public function saveChannel(int $id, array $data): void
    {
        $code = self::code($data, 'code', 48);
        $name = self::text($data, 'name');
        $adapterID = self::integer($data, 'upstream_adapter_id', 1, 999999999);
        $adapter = $this->upstreamAdapter($adapterID);
        Team::check($adapter !== [], '请选择上游接入');
        Team::check(($adapter['state'] ?? '') === 'ACTIVE', '所选上游接入未启用');
        Team::check(($adapter['credential_profile'] ?? 'none') !== 'none', '沙盒模拟不入运营配置，请选真实上游；本地待支付/模拟成功由 OpenAPI 环境变量控制');
        $provider = strtolower(trim((string) ($adapter['provider_family'] ?? '')));
        Team::check($provider !== '', '上游接入缺少 provider_family');
        $allocation = self::text($data, 'allocation', 12);
        Team::check(in_array($allocation, ['OPEN','ASSIGNED'], true), '请选择分配模式');
        $priority = self::integer($data, 'priority', 0, 100000);
        $weight = self::integer($data, 'weight', 1, 10000);
        $client = self::text($data, 'client', 120, false);
        $secret = self::text($data, 'secret', 255, false);
        $signing = self::text($data, 'signing', 255, false);
        $apiBase = self::text($data, 'api_base_url', 255, false);
        $upstreamEnv = strtolower(self::text($data, 'upstream_env', 16, false));
        Team::check($upstreamEnv === '' || in_array($upstreamEnv, ['sandbox', 'production'], true), '上游环境须为 sandbox 或 production');
        [$payerFields, $documents] = self::parsePayerPolicyInput($data);
        $values = [$name,$provider,$adapterID,$allocation,$priority,$weight,$client,$secret !== '' ? Identity::encrypt($secret) : null,$signing !== '' ? Identity::encrypt($signing) : null,$secret !== '' ? substr($secret,-4) : null,$apiBase,$upstreamEnv,self::json($payerFields),self::json($documents)];
        if ($id) {
            $old = $this->db->one('SELECT code,provider,upstream_adapter_id,state FROM fizzpay_channel WHERE id=?', [$id]);
            Team::check($old && $old['code'] === $code, '渠道代码创建后不能修改');
            Team::check($old['state'] !== 'ACTIVE' || (int) $old['upstream_adapter_id'] === $adapterID, '调整上游接入前请停用渠道');
            $this->db->rows('UPDATE fizzpay_channel SET name=?,provider=?,upstream_adapter_id=?,allocation=?,priority=?,weight=?,public_client=?,encrypted_secret=COALESCE(?,encrypted_secret),encrypted_signing=COALESCE(?,encrypted_signing),secret_tail=COALESCE(?,secret_tail),api_base_url=?,upstream_env=?,required_fields=?,documents=? WHERE id=?', [...$values,$id]);
        } else {
            Team::check(!$this->db->one('SELECT id FROM fizzpay_channel WHERE code=?', [$code]), '渠道代码已存在');
            $this->db->rows('INSERT INTO fizzpay_channel(name,provider,upstream_adapter_id,allocation,priority,weight,public_client,encrypted_secret,encrypted_signing,secret_tail,api_base_url,upstream_env,required_fields,documents,code) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)', [...$values,$code]);
        }
        $credentialProfile = (string) ($adapter['credential_profile'] ?? '');
        if ($credentialProfile === 'gate_openplatform' && $id > 0) {
            $callback = self::text($data, 'callback_url', 500, false);
            $plat = $this->upstreamPlatform('gate');
            $platEnv = $upstreamEnv !== '' ? $upstreamEnv : (string) ($plat['upstream_env'] ?? 'sandbox');
            $rawBase = $apiBase !== '' ? $apiBase : (string) ($plat['api_base_url'] ?? '');
            $platBase = \app\fizzpay\upstream\gate\GateHttpClient::resolveBaseUrl($rawBase, $platEnv);
            $this->saveUpstreamPlatform('gate', [
                'api_base_url' => $platBase,
                'upstream_env' => $platEnv,
                'callback_url' => $callback,
            ]);
        }
        if ($credentialProfile === 'bkpay_openapi' && $id > 0) {
            $callback = self::text($data, 'callback_url', 500, false);
            $plat = $this->upstreamPlatform('bkpay');
            $platEnv = $upstreamEnv !== '' ? $upstreamEnv : (string) ($plat['upstream_env'] ?? 'production');
            $rawBase = $apiBase !== '' ? $apiBase : (string) ($plat['api_base_url'] ?? '');
            $platBase = \app\fizzpay\upstream\bkpay\BkPayHttpClient::resolveBaseUrl($rawBase, $platEnv);
            $this->saveUpstreamPlatform('bkpay', [
                'api_base_url' => $platBase,
                'upstream_env' => $platEnv,
                'callback_url' => $callback,
            ]);
        }
    }

    public function setChannelState(int $id, bool $active): void
    {
        $this->db->tx(function () use ($id,$active): void {
            $row = $this->db->one('SELECT * FROM fizzpay_channel WHERE id=? FOR UPDATE', [$id]);
            Team::check((bool) $row, '未找到渠道');
            if ($active) {
                Team::check((bool) $this->db->one('SELECT id FROM fizzpay_channel_capability WHERE channel_id=? LIMIT 1', [$id]), '请先配置渠道路由');
                $profile = 'none';
                if (!empty($row['upstream_adapter_id'])) {
                    $ad = $this->upstreamAdapter((int) $row['upstream_adapter_id']);
                    $profile = (string) ($ad['credential_profile'] ?? 'none');
                } elseif (($row['provider'] ?? '') === 'gate') {
                    $profile = 'gate_openplatform';
                }
                if ($profile === 'none') {
                    // mock 等无凭证要求
                } elseif ($profile === 'gate_openplatform') {
                    Team::check($row['public_client'] && $row['encrypted_secret'], 'Gate 渠道需配置 ClientId 与 Payment API Secret');
                } elseif ($profile === 'bkpay_openapi') {
                    Team::check($row['public_client'] && $row['encrypted_secret'], 'BKPay 渠道需配置商户号与 API 密钥');
                } else {
                    Team::check($row['public_client'] && $row['encrypted_secret'] && $row['encrypted_signing'], '渠道凭证尚未配齐');
                }
            }
            $this->db->rows('UPDATE fizzpay_channel SET state=? WHERE id=?', [$active ? 'ACTIVE' : 'DISABLED',$id]);
        });
    }

    public function capabilities(int $channel): array
    {
        return $this->db->rows('SELECT c.*,m.code,m.kind,m.name AS method_name FROM fizzpay_channel_capability c JOIN fizzpay_payment_method m ON m.id=c.method_id WHERE c.channel_id=? ORDER BY m.name,c.currency', [$channel]);
    }

    public function saveCapability(int $channel, array $data): void
    {
        Team::check((bool) $this->db->one('SELECT id FROM fizzpay_channel WHERE id=?', [$channel]), '未找到渠道');
        $method = $this->db->one('SELECT id,flows,default_flow,countries,currencies FROM fizzpay_payment_method WHERE id=?', [(int) ($data['method_id'] ?? 0)]);
        Team::check((bool) $method, '请选择有效的支付方式');
        $flow = self::text($data, 'flow', 32);
        $currencies = self::codes($data['currencies'] ?? [], 3);
        $countries = self::codes($data['countries'] ?? [], 2);
        if (!$currencies) {
            $currencies = [''];
        }
        if (!$countries) {
            $countries = [''];
        }
        $minimum = self::integer($data, 'minimum', 1, 999999999999);
        $maximum = ($data['maximum'] ?? '') === '' ? null : self::integer($data, 'maximum', $minimum, 999999999999);
        $flows = json_decode($method['flows'] ?? '[]', true) ?: [];
        $allowedCurrencies = json_decode($method['currencies'] ?? '[]', true) ?: [];
        $allowedCountries = json_decode($method['countries'] ?? '[]', true) ?: [];
        Team::check($method && in_array($flow, $flows, true), '流程须属于该支付方式已支持的范围');
        foreach ($currencies as $currency) {
            Team::check($currency === '' || (!$allowedCurrencies || in_array($currency, $allowedCurrencies, true)), '币种须在支付方式已配置范围内');
        }
        foreach ($countries as $country) {
            Team::check($country === '' || (!$allowedCountries || in_array($country, $allowedCountries, true)), 'IP 限制须在支付配置已配置范围内');
        }
        $inserted = 0;
        foreach ($currencies as $currency) {
            foreach ($countries as $country) {
                $this->db->rows('INSERT INTO fizzpay_channel_capability(channel_id,method_id,flow,currency,country,minimum,maximum) VALUES(?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE minimum=?,maximum=?', [$channel, $method['id'], $flow, $currency, $country, $minimum, $maximum, $minimum, $maximum]);
                $inserted++;
            }
        }
        Team::check($inserted > 0, '请至少配置一条路由');
    }

    public function updateCapability(int $channel, array $data): void
    {
        Team::check((bool) $this->db->one('SELECT id FROM fizzpay_channel WHERE id=?', [$channel]), '未找到渠道');
        $methodId = (int) ($data['method_id'] ?? 0);
        Team::check($methodId > 0, '请选择支付方式');
        Team::check(
            (bool) $this->db->one('SELECT id FROM fizzpay_channel_capability WHERE channel_id=? AND method_id=? LIMIT 1', [$channel, $methodId]),
            '该支付方式尚未配置路由，请用添加路由'
        );
        $flow = self::text($data, 'flow', 32);
        Team::check(
            (bool) $this->db->one('SELECT id FROM fizzpay_channel_capability WHERE channel_id=? AND method_id=? AND flow=? LIMIT 1', [$channel, $methodId, $flow]),
            '所选流程在该支付方式下尚未配置'
        );
        $currencies = self::codes($data['currencies'] ?? [], 3);
        $countries = self::codes($data['countries'] ?? [], 2);
        if (!$currencies) {
            $currencies = [''];
        }
        if (!$countries) {
            $countries = [''];
        }
        $minimum = self::integer($data, 'minimum', 1, 999999999999);
        $maximum = ($data['maximum'] ?? '') === '' ? null : self::integer($data, 'maximum', $minimum, 999999999999);
        $updated = 0;
        foreach ($currencies as $currency) {
            foreach ($countries as $country) {
                $row = $this->db->one(
                    'SELECT id FROM fizzpay_channel_capability WHERE channel_id=? AND method_id=? AND flow=? AND currency=? AND country=?',
                    [$channel, $methodId, $flow, $currency, $country]
                );
                Team::check((bool) $row, '所选币种/国家须为已添加的路由组合');
                $this->db->rows('UPDATE fizzpay_channel_capability SET minimum=?,maximum=? WHERE id=?', [$minimum, $maximum, $row['id']]);
                $updated++;
            }
        }
        Team::check($updated > 0, '请至少勾选一条已配置的路由');
    }

    public function updateCapabilityAmount(int $channel, int $capabilityId, array $data): void
    {
        Team::check((bool) $this->db->one('SELECT id FROM fizzpay_channel WHERE id=?', [$channel]), '未找到渠道');
        Team::check(
            (bool) $this->db->one('SELECT id FROM fizzpay_channel_capability WHERE id=? AND channel_id=?', [$capabilityId, $channel]),
            '未找到该路由'
        );
        $minimum = self::integer($data, 'minimum', 1, 999999999999);
        $maximum = ($data['maximum'] ?? '') === '' ? null : self::integer($data, 'maximum', $minimum, 999999999999);
        $this->db->rows('UPDATE fizzpay_channel_capability SET minimum=?,maximum=? WHERE id=? AND channel_id=?', [$minimum, $maximum, $capabilityId, $channel]);
    }

    public function removeCapability(int $channel, int $capabilityId): void
    {
        Team::check((bool) $this->db->one('SELECT id FROM fizzpay_channel WHERE id=?', [$channel]), '未找到渠道');
        Team::check((bool) $this->db->one('SELECT id FROM fizzpay_channel_capability WHERE id=? AND channel_id=?', [$capabilityId, $channel]), '未找到该路由');
        $this->db->rows('DELETE FROM fizzpay_channel_capability WHERE id=? AND channel_id=?', [$capabilityId, $channel]);
    }

    public function assign(int $channel, int $shop, bool $assigned): void
    {
        Team::check((bool) $this->db->one('SELECT id FROM team_shop WHERE id=?', [$shop]), '未找到商户');
        if ($assigned) {
            $this->db->rows('INSERT INTO fizzpay_channel_shop(channel_id,shop_id) VALUES(?,?) ON DUPLICATE KEY UPDATE shop_id=shop_id', [$channel,$shop]);
        } else {
            $this->db->rows('DELETE FROM fizzpay_channel_shop WHERE channel_id=? AND shop_id=?', [$channel,$shop]);
        }
    }

    public function assignments(int $channel): array
    {
        return array_column($this->db->rows('SELECT shop_id FROM fizzpay_channel_shop WHERE channel_id=? ORDER BY shop_id', [$channel]), 'shop_id');
    }

    public function simulate(int $shop, int $methodId, string $flow, string $currency, string $country, int $amount): array
    {
        Team::check($shop > 0, '请选择商户');
        Team::check($amount >= 0, '金额无效');
        $flow = trim($flow);
        $country = strtoupper(trim($country));
        $currency = trim($currency);
        if ($methodId <= 0) {
            $merged = [];
            foreach ($this->shopMethods($shop) as $method) {
                $mid = (int) $method['id'];
                foreach ($this->simulateMethod($shop, $mid, $flow, $currency, $country, $amount) as $row) {
                    $row['method_id'] = $mid;
                    $merged[] = $row;
                }
            }

            return $merged;
        }

        return $this->simulateMethod($shop, $methodId, $flow, $currency, $country, $amount);
    }

    private function simulateMethod(int $shop, int $methodId, string $flow, string $currency, string $country, int $amount): array
    {
        $method = $this->db->one('SELECT * FROM fizzpay_payment_method WHERE id=?', [$methodId]);
        Team::check((bool) $method, '支付方式不存在');
        $allowedCountries = json_decode($method['countries'] ?? '[]', true) ?: [];
        $allowedCurrencies = json_decode($method['currencies'] ?? '[]', true) ?: [];
        $allowedFlows = json_decode($method['flows'] ?? '[]', true) ?: [];
        $label = self::methodDisplayLabel($method);
        $plans = $this->shopPlansForMethod($shop, $methodId);
        $planLabel = $this->formatShopPlanLabel($plans);
        $planSort = implode("\0", array_column($plans, 'name'));
        $methodSort = $label;
        $subscribed = in_array($methodId, array_map('intval', array_column($this->shopMethods($shop), 'id')), true);
        $caps = $this->db->rows('SELECT c.*,a.code,a.name,a.provider,a.priority,a.weight,a.state,a.allocation,a.required_fields AS channel_required_fields,a.documents AS channel_documents,EXISTS(SELECT 1 FROM fizzpay_channel_shop s WHERE s.channel_id=a.id AND s.shop_id=?) AS assigned FROM fizzpay_channel a LEFT JOIN fizzpay_channel_capability c ON a.id=c.channel_id AND c.method_id=? ORDER BY a.priority,a.id,c.id', [$shop, $methodId]);
        foreach ($caps as &$row) {
            $row['method_id'] = $methodId;
            $row['method_label'] = $label;
            $row['plan_label'] = $planLabel;
            $row['plan_sort'] = $planSort;
            $row['method_sort'] = $methodSort;
            $row['match'] = match (true) {
                $allowedCountries !== [] && $country !== '' && !in_array($country, $allowedCountries, true) => '交易国家不在该方式适用范围内',
                $allowedCurrencies !== [] && $currency !== '' && !in_array($currency, $allowedCurrencies, true) => '交易币种不在该方式适用范围内',
                $allowedFlows !== [] && $flow !== '' && !in_array($flow, $allowedFlows, true) => '流程不在该方式支持范围内',
                !$method['active'] || !$subscribed => '商户未开通或方式已停用',
                $row['state'] !== 'ACTIVE' => '渠道未启用',
                $row['allocation'] === 'ASSIGNED' && !$row['assigned'] => '渠道未分配给商户',
                !$row['id'] => '无此支付方式的渠道路由',
                $flow !== '' && $row['flow'] !== $flow || ($currency !== '' && $row['currency'] !== '' && $row['currency'] !== $currency) => '流程或币种不匹配',
                $row['country'] !== '' && $country !== '' && $row['country'] !== $country => '国家不匹配',
                $amount > 0 && ($amount < (int) $row['minimum'] || ($row['maximum'] !== null && $amount > (int) $row['maximum'])) => '超出渠道金额范围',
                default => '候选',
            };
        }
        unset($row);

        return $caps;
    }

    public function plans(): array
    {
        return $this->db->rows('SELECT p.*,(SELECT COUNT(*) FROM fizzpay_plan_method m WHERE m.plan_id=p.id) AS methods,(SELECT COUNT(*) FROM fizzpay_fee_template f WHERE f.plan_id=p.id) AS templates,(SELECT COUNT(*) FROM fizzpay_plan_shop s WHERE s.plan_id=p.id) AS shops FROM fizzpay_plan p ORDER BY p.code');
    }

    public function planMethods(int $id): array
    {
        return array_map('intval', array_column($this->db->rows('SELECT method_id FROM fizzpay_plan_method WHERE plan_id=? ORDER BY method_id', [$id]), 'method_id'));
    }

    public function subscribers(int $id): array
    {
        return $this->db->rows('SELECT s.id,s.code,s.name FROM fizzpay_plan_shop p JOIN team_shop s ON s.id=p.shop_id WHERE p.plan_id=? ORDER BY s.code', [$id]);
    }

    /** @return list<string> */
    public function merchantCodesBoundOtherPlans(int $planId): array
    {
        return array_column(
            $this->db->rows('SELECT s.code FROM fizzpay_plan_shop ps JOIN team_shop s ON s.id=ps.shop_id WHERE ps.plan_id<>? ORDER BY s.code', [$planId]),
            'code'
        );
    }

    private function assertMerchantSinglePlan(int $shopId, int $planId, string $shopCode): void
    {
        $bound = $this->db->one(
            'SELECT p.name FROM fizzpay_plan_shop ps JOIN fizzpay_plan p ON p.id=ps.plan_id WHERE ps.shop_id=? AND ps.plan_id<>? LIMIT 1',
            [$shopId, $planId]
        );
        if ($bound) {
            Team::check(false, '商户 ' . $shopCode . ' 已绑定商户配置「' . $bound['name'] . '」。一个商户只能订阅一套配置，请先在原配置中退订后再订阅。');
        }
    }

    public function savePlan(int $id, array $data): int
    {
        $code = self::code($data,'code',48);
        $name = self::text($data,'name');
        $description = self::text($data,'description',255,false);
        $methods = array_values(array_unique(array_map('intval',(array) ($data['method_ids'] ?? []))));
        return $this->db->tx(function () use ($id,$code,$name,$description,$methods): int {
            if (!$id) {
                Team::check(!$this->db->one('SELECT id FROM fizzpay_plan WHERE code=?', [$code]), '方案代码已存在');
                $this->db->rows('INSERT INTO fizzpay_plan(code,name,description) VALUES(?,?,?)', [$code,$name,$description]);
                $id = (int) $this->db->db->lastInsertId();
            } else {
                $plan = $this->db->one('SELECT code FROM fizzpay_plan WHERE id=? FOR UPDATE', [$id]);
                Team::check($plan && $plan['code'] === $code, '方案代码不能修改');
                $this->db->rows('UPDATE fizzpay_plan SET name=?,description=?,version=version+1 WHERE id=?', [$name,$description,$id]);
                $this->db->rows('DELETE FROM fizzpay_plan_method WHERE plan_id=?', [$id]);
            }
            foreach ($methods as $method) $this->db->rows('INSERT INTO fizzpay_plan_method(plan_id,method_id) VALUES(?,?)', [$id,$method]);
            return $id;
        });
    }

    public function deletePlan(int $id): void
    {
        $this->db->tx(function () use ($id): void {
            $this->db->one('SELECT id FROM fizzpay_plan WHERE id=? FOR UPDATE', [$id]);
            Team::check(!$this->subscribers($id), '请先处理该方案的订阅商户');
            $this->db->rows('DELETE FROM fizzpay_plan WHERE id=?', [$id]);
        });
    }

    public function subscriptionPreview(int $plan, mixed $codes, bool $subscribe): array
    {
        if (is_array($codes)) {
            $items = array_values(array_unique(array_filter(array_map(static fn ($code): string => trim((string) $code), $codes))));
        } elseif (is_string($codes)) {
            $items = array_values(array_unique(array_filter(preg_split('/[\s,，]+/u', trim($codes)))));
        } else {
            $items = [];
        }
        Team::check($items && count($items) <= 500, '请选择 1 至 500 个商户');
        $existing = array_map('intval', array_column($this->subscribers($plan), 'id'));
        $methods = $this->planMethods($plan);
        $output = [];
        foreach ($items as $code) {
            $shop = $this->db->one('SELECT id,code,name FROM team_shop WHERE code=?', [$code]);
            if (!$shop) { $output[] = ['code'=>$code,'state'=>'未找到商户','change'=>[],'keep'=>[]]; continue; }
            $id = (int) $shop['id'];
            $others = array_map('intval', array_column($this->db->rows('SELECT DISTINCT m.method_id FROM fizzpay_plan_shop s JOIN fizzpay_plan_method m ON m.plan_id=s.plan_id JOIN fizzpay_payment_method p ON p.id=m.method_id AND p.active=1 WHERE s.shop_id=? AND s.plan_id<>?', [$id,$plan]), 'method_id'));
            $active = array_map('intval', array_column($this->db->rows('SELECT m.method_id FROM fizzpay_plan_method m JOIN fizzpay_payment_method p ON p.id=m.method_id AND p.active=1 WHERE m.plan_id=?', [$plan]), 'method_id'));
            $changed = $subscribe !== in_array($id,$existing,true);
            $output[] = ['id'=>$id,'code'=>$code,'state'=>$changed ? '待执行' : '无变化','change'=>$changed ? array_values(array_diff($active,$others)) : [],'keep'=>array_values(array_intersect($active,$others))];
        }
        return ['rows'=>$output,'hash'=>hash('sha256',self::json([$plan,$subscribe,$methods,$output]))];
    }

    public function subscriptions(int $plan, mixed $codes, bool $subscribe, ?string $previewHash = null): void
    {
        $this->db->tx(function () use ($plan, $codes, $subscribe, $previewHash): void {
            Team::check((bool) $this->db->one('SELECT id FROM fizzpay_plan WHERE id=? FOR UPDATE', [$plan]), '未找到方案');
            $result = $this->subscriptionPreview($plan, $codes, $subscribe);
            if ($previewHash !== null && $previewHash !== '') {
                Team::check(hash_equals($result['hash'], $previewHash), '配置或商户列表已变化，请重试');
            }
            foreach ($result['rows'] as $row) {
                Team::check($row['state'] !== '未找到商户', '商户号 ' . $row['code'] . ' 不存在');
            }
            $applied = 0;
            foreach ($result['rows'] as $row) {
                if ($row['state'] !== '待执行') {
                    continue;
                }
                $applied++;
                if ($subscribe) {
                    $this->assertMerchantSinglePlan((int) $row['id'], $plan, (string) $row['code']);
                    $this->db->rows('INSERT INTO fizzpay_plan_shop(plan_id,shop_id) VALUES(?,?)', [$plan, $row['id']]);
                    $this->copyFees($plan, (int) $row['id']);
                } else {
                    $this->db->rows('DELETE FROM fizzpay_plan_shop WHERE plan_id=? AND shop_id=?', [$plan, $row['id']]);
                }
            }
            Team::check($applied > 0, $subscribe ? '所选商户均已订阅本方案' : '所选商户均未订阅本方案');
        });
    }

    public function templates(int $plan): array
    {
        return $this->db->rows('SELECT f.*,m.name,m.kind FROM fizzpay_fee_template f JOIN fizzpay_payment_method m ON m.id=f.method_id WHERE f.plan_id=? ORDER BY m.code,f.currency', [$plan]);
    }

    public function saveFee(int $plan, array $data): void
    {
        $feeId = (int) ($data['fee_id'] ?? 0);
        $bps = self::ratePercentToBps($data);
        $fixedRaw = trim((string) ($data['fixed'] ?? ''));
        $this->db->tx(function () use ($plan, $feeId, $bps, $fixedRaw, $data): void {
            if ($feeId) {
                $row = $this->db->one('SELECT id,method_id,currency FROM fizzpay_fee_template WHERE id=? AND plan_id=?', [$feeId, $plan]);
                Team::check((bool) $row, '费率模板不存在');
                $method = (int) $row['method_id'];
                $currency = (string) $row['currency'];
                $parseCurrency = $this->feeTemplateMoneyCurrency($method, $currency);
                $fixed = $fixedRaw === '' || in_array($fixedRaw, ['0', '0.00'], true) ? 0 : Money::parse($fixedRaw, $parseCurrency);
                Team::check($bps > 0 || $fixed > 0, '比例与固定费至少填写一项');
                $this->db->rows('UPDATE fizzpay_fee_template SET bps=?,fixed_minor=? WHERE id=?', [$bps, $fixed, $feeId]);
                $this->pushPlanFeeToSubscribers($plan, $method, $currency);
                return;
            }
            $method = (int) ($data['method_id'] ?? 0);
            Team::check(in_array($method, $this->planMethods($plan), true), '费率方式须属于当前方案');
            $currency = $this->feeTemplatePricingCurrency($data['currency'] ?? null);
            if ($currency !== '') {
                $this->assertMethodCurrency($method, $currency, '计价币种须在支付方式已配置范围内');
            }
            $parseCurrency = $this->feeTemplateMoneyCurrency($method, $currency);
            $fixed = $fixedRaw === '' || in_array($fixedRaw, ['0', '0.00'], true) ? 0 : Money::parse($fixedRaw, $parseCurrency);
            Team::check($bps > 0 || $fixed > 0, '比例与固定费至少填写一项');
            Team::check(
                !(bool) $this->db->one('SELECT id FROM fizzpay_fee_template WHERE plan_id=? AND method_id=? AND currency=?', [$plan, $method, $currency]),
                '该支付方式在此计价币种下已有模板，请在列表中点击编辑修改'
            );
            if ($currency === '') {
                Team::check(
                    !(bool) $this->db->one('SELECT id FROM fizzpay_fee_template WHERE plan_id=? AND method_id=? AND currency<>?', [$plan, $method, '']),
                    '该支付方式已有分币种费率模板，不能新增「全部」'
                );
            } else {
                Team::check(
                    !(bool) $this->db->one('SELECT id FROM fizzpay_fee_template WHERE plan_id=? AND method_id=? AND currency=?', [$plan, $method, '']),
                    '该支付方式已有「全部」费率模板，不能按单币种新增'
                );
            }
            $this->db->rows('INSERT INTO fizzpay_fee_template(plan_id,method_id,currency,bps,fixed_minor) VALUES(?,?,?,?,?)', [$plan, $method, $currency, $bps, $fixed]);
            $this->pushPlanFeeToSubscribers($plan, $method, $currency);
        });
    }

    public function deleteFee(int $plan, int $feeId): void
    {
        $this->db->tx(function () use ($plan, $feeId): void {
            $row = $this->db->one('SELECT id,method_id,currency FROM fizzpay_fee_template WHERE id=? AND plan_id=?', [$feeId, $plan]);
            Team::check((bool) $row, '费率模板不存在');
            $this->db->rows('DELETE FROM fizzpay_fee_template WHERE id=?', [$feeId]);
            $methodId = (int) $row['method_id'];
            $templateCurrency = (string) $row['currency'];
            foreach ($this->subscribers($plan) as $shop) {
                $shopId = (int) $shop['id'];
                $currencies = $this->feeSyncTargetCurrencies($shopId, $methodId, $templateCurrency);
                foreach ($currencies as $cur) {
                    $this->db->rows(
                        'DELETE FROM fizzpay_shop_fee WHERE shop_id=? AND method_id=? AND channel_id=0 AND currency=?',
                        [$shopId, $methodId, $cur]
                    );
                }
            }
        });
    }

    public static function feeTemplatePricingLabel(string $currency): string
    {
        return $currency === '' ? '全部' : $currency;
    }

    private function feeTemplatePricingCurrency(mixed $raw): string
    {
        $code = trim((string) $raw);
        if ($code === '') {
            return '';
        }

        return Money::currency($code);
    }

    /** @return list<string> */
    private function feeTemplateMethodCurrencies(int $methodId): array
    {
        $allowed = json_decode($this->db->one('SELECT currencies FROM fizzpay_payment_method WHERE id=?', [$methodId])['currencies'] ?? '[]', true) ?: [];
        if (!$allowed) {
            return array_keys(Money::SYMBOLS);
        }

        return array_values(array_map(static fn ($c) => Money::currency((string) $c), $allowed));
    }

    private function feeTemplateMoneyCurrency(int $methodId, string $templateCurrency): string
    {
        if ($templateCurrency !== '') {
            return $templateCurrency;
        }
        $codes = $this->feeTemplateMethodCurrencies($methodId);

        return $codes[0] ?? 'USD';
    }

    private function shopPlansForMethod(int $shop, int $methodId): array
    {
        return $this->db->rows(
            'SELECT p.name,p.code FROM fizzpay_plan p JOIN fizzpay_plan_shop ps ON ps.plan_id=p.id JOIN fizzpay_plan_method pm ON pm.plan_id=p.id AND pm.method_id=? WHERE ps.shop_id=? ORDER BY p.name',
            [$methodId, $shop]
        );
    }

    private function formatShopPlanLabel(array $plans): string
    {
        if (!$plans) {
            return '—';
        }

        return implode('、', array_column($plans, 'name'));
    }

    private function assertMethodCurrency(int $methodId, string $currency, string $message): void
    {
        $allowed = json_decode($this->db->one('SELECT currencies FROM fizzpay_payment_method WHERE id=?', [$methodId])['currencies'] ?? '[]', true) ?: [];
        if (!$allowed) {
            return;
        }
        Team::check(in_array($currency, $allowed, true), $message);
    }

    /** @return list<string> */
    private function routableMethodCurrencies(int $shop, int $methodId): array
    {
        $codes = [];
        foreach ($this->simulateMethod($shop, $methodId, '', '', '', 0) as $row) {
            if (($row['match'] ?? '') !== '候选') {
                continue;
            }
            $cur = trim((string) ($row['currency'] ?? ''));
            if ($cur !== '' && !in_array($cur, $codes, true)) {
                $codes[] = $cur;
            }
        }
        sort($codes);

        return $codes;
    }

    /** @return list<string> */
    private function feeSyncTargetCurrencies(int $shop, int $methodId, string $templateCurrency): array
    {
        if ($templateCurrency !== '') {
            return [$templateCurrency];
        }
        $routable = $this->routableMethodCurrencies($shop, $methodId);
        if ($routable !== []) {
            return $routable;
        }

        return $this->feeTemplateMethodCurrencies($methodId);
    }

    /** @return ?array{bps:int,fixed_minor:int,fixed_currency:string,currency:string,method_id:int} */
    private function planUniversalFeeTemplate(int $shop, int $methodId): ?array
    {
        $row = $this->db->one(
            'SELECT f.bps,f.fixed_minor FROM fizzpay_fee_template f JOIN fizzpay_plan_shop ps ON ps.plan_id=f.plan_id WHERE ps.shop_id=? AND f.method_id=? AND f.currency=? LIMIT 1',
            [$shop, $methodId, '']
        );
        if (!$row) {
            return null;
        }

        return [
            'method_id' => $methodId,
            'currency' => '',
            'bps' => (int) $row['bps'],
            'fixed_minor' => (int) $row['fixed_minor'],
            'fixed_currency' => '',
        ];
    }

    /** @return ?array{bps:int,fixed_minor:int,fixed_currency:string,currency:string,method_id:int} */
    private function resolveShopMethodFeeRow(int $shop, int $methodId, string $currency): ?array
    {
        return $this->resolveShopMethodFeeRowAt($shop, $methodId, $currency, gmdate('Y-m-d H:i:s'));
    }

    /** @return ?array{bps:int,fixed_minor:int,fixed_currency:string,currency:string,method_id:int} */
    private function resolveShopMethodFeeRowAt(int $shop, int $methodId, string $currency, string $asOfUtc): ?array
    {
        $currency = Money::currency($currency);
        $row = $this->db->one(
            'SELECT method_id,currency,bps,fixed_minor,fixed_currency FROM fizzpay_shop_fee WHERE shop_id=? AND method_id=? AND channel_id=0 AND currency=? AND starts_at<=? ORDER BY starts_at DESC,id DESC LIMIT 1',
            [$shop, $methodId, $currency, $asOfUtc],
        );
        if ($row) {
            return $row;
        }
        $tpl = $this->planUniversalFeeTemplate($shop, $methodId);
        if (!$tpl) {
            return null;
        }

        return [
            'method_id' => $methodId,
            'currency' => $currency,
            'bps' => $tpl['bps'],
            'fixed_minor' => $tpl['fixed_minor'],
            'fixed_currency' => $currency,
        ];
    }

    private function pushPlanFeeToSubscribers(int $plan, int $methodId, string $currency): void
    {
        $fee = $this->db->one('SELECT bps,fixed_minor FROM fizzpay_fee_template WHERE plan_id=? AND method_id=? AND currency=?', [$plan, $methodId, $currency]);
        if (!$fee) {
            return;
        }
        $starts = gmdate('Y-m-d H:i:s');
        foreach ($this->subscribers($plan) as $shop) {
            $shopId = (int) $shop['id'];
            $targets = $this->feeSyncTargetCurrencies($shopId, $methodId, $currency);
            if ($targets === []) {
                continue;
            }
            foreach ($targets as $cur) {
                $this->db->rows(
                    'INSERT INTO fizzpay_shop_fee(shop_id,method_id,channel_id,currency,bps,fixed_minor,fixed_currency,starts_at) VALUES(?,?,0,?,?,?,?,?) ON DUPLICATE KEY UPDATE bps=VALUES(bps),fixed_minor=VALUES(fixed_minor),fixed_currency=VALUES(fixed_currency)',
                    [$shopId, $methodId, $cur, (int) $fee['bps'], (int) $fee['fixed_minor'], $cur, $starts]
                );
            }
        }
    }

    private function copyFees(int $plan, int $shop, ?string $starts = null): void
    {
        foreach ($this->templates($plan) as $fee) {
            $templateCurrency = (string) ($fee['currency'] ?? '');
            $methodId = (int) $fee['method_id'];
            $targets = $this->feeSyncTargetCurrencies($shop, $methodId, $templateCurrency);
            foreach ($targets as $cur) {
                $key = [$shop, $fee['method_id'], $cur];
                if ($starts === null && $this->db->one('SELECT id FROM fizzpay_shop_fee WHERE shop_id=? AND method_id=? AND channel_id=0 AND currency=? LIMIT 1', $key)) {
                    continue;
                }
                $this->db->rows(
                    'INSERT INTO fizzpay_shop_fee(shop_id,method_id,currency,bps,fixed_minor,fixed_currency,starts_at) VALUES(?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE id=id',
                    [...$key, $fee['bps'], $fee['fixed_minor'], $cur, $starts ?? gmdate('Y-m-d H:i:s')]
                );
            }
        }
    }

    public function saveShopFee(int $shop, int $actor, array $data): void
    {
        $method = self::integer($data, 'method_id', 1, PHP_INT_MAX);
        $channel = self::integer($data, 'channel_id', 0, PHP_INT_MAX);
        $currency = Money::currency($data['currency'] ?? null);
        $code = Money::currency($data['fixed_currency'] ?? null);
        $fixed = in_array($data['fixed'] ?? '', ['0','0.0','0.00'],true) ? 0 : Money::parse($data['fixed'] ?? null,$code);
        $bps = self::integer($data, 'bps', 0, 10000);
        $raw = self::text($data, 'starts_at', 16, false);
        $start = $raw === '' ? null : \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$raw,new \DateTimeZone('UTC'));
        Team::check($raw === '' || ($start && $start->format('Y-m-d\TH:i') === $raw && $start->getTimestamp() > time()), '请输入未来的生效时间，留空立即生效');
        $this->db->tx(function () use ($shop,$actor,$method,$channel,$currency,$code,$fixed,$bps,$start): void {
            Team::check((bool) $this->db->one('SELECT id FROM team_shop WHERE id=? FOR UPDATE',[$shop]),'未找到商户');
            Team::check((bool) $this->db->one('SELECT id FROM fizzpay_payment_method WHERE id=?',[$method]),'未知支付方式');
            Team::check(!$channel || (bool) $this->db->one('SELECT channel_id FROM fizzpay_channel_capability WHERE channel_id=? AND method_id=? AND (currency=? OR currency="") LIMIT 1',[$channel,$method,$currency]),'渠道没有该支付方式及币种的能力');
            $time = $start?->format('Y-m-d H:i:s') ?? gmdate('Y-m-d H:i:s');
            $dimension = [$shop,$method,$channel,$currency,$time];
            Team::check(!$this->db->one('SELECT id FROM fizzpay_shop_fee WHERE shop_id=? AND method_id=? AND channel_id=? AND currency=? AND starts_at=?',$dimension),'同一费率维度和时间已存在');
            $this->db->rows('INSERT INTO fizzpay_shop_fee(shop_id,method_id,channel_id,currency,starts_at,bps,fixed_minor,fixed_currency) VALUES(?,?,?,?,?,?,?,?)',[...$dimension,$bps,$fixed,$code]);
            $this->db->audit($actor,$shop,'设置商户费率',$currency . ' · 版本 #' . $this->db->db->lastInsertId());
        });
    }

    /**
     * @return ?array{bps:int,fixed_minor:int,fixed_currency:string,currency:string}
     */
    public function feeRowAt(int $shop, int $method, int $channel, string $currency, ?string $asOfUtc = null): ?array
    {
        $currency = Money::currency($currency);
        $asOf = $asOfUtc ?? gmdate('Y-m-d H:i:s');
        $fee = null;
        if ($channel > 0) {
            $fee = $this->db->one(
                'SELECT currency,bps,fixed_minor,fixed_currency FROM fizzpay_shop_fee WHERE shop_id=? AND method_id=? AND channel_id=? AND currency=? AND starts_at<=? ORDER BY starts_at DESC,id DESC LIMIT 1',
                [$shop, $method, $channel, $currency, $asOf],
            );
        }
        if (!$fee) {
            $fee = $this->resolveShopMethodFeeRowAt($shop, $method, $currency, $asOf);
        }
        if (!$fee) {
            return null;
        }

        return [
            'bps' => (int) $fee['bps'],
            'fixed_minor' => (int) $fee['fixed_minor'],
            'fixed_currency' => (string) $fee['fixed_currency'],
            'currency' => (string) ($fee['currency'] ?? $currency),
        ];
    }

    /** @return ?array{bps:int,fixed_minor:int,fixed_currency:string,currency:string} */
    public function feePricingSnapshot(int $shop, int $method, int $channel, string $currency, ?string $asOfUtc = null): ?array
    {
        return $this->feeRowAt($shop, $method, $channel, $currency, $asOfUtc);
    }

    public function quoteFee(int $shop, int $method, int $channel, string $currency, int $amount): int
    {
        return $this->quoteFromRateRow($this->feeRowAt($shop, $method, $channel, $currency), $currency, $amount, true);
    }

    /** 渠道向上游支付的成本（bps + 固定费），与商户手续费拆分后形成平台毛利。 */
    public function quoteChannelCost(int $channel, int $method, string $currency, int $amount, ?string $asOfUtc = null): int
    {
        if ($channel <= 0 || $amount <= 0) {
            return 0;
        }
        $row = $this->channelCostRowAt($channel, $method, $currency, $asOfUtc ?? gmdate('Y-m-d H:i:s'));

        return $this->quoteFromRateRow($row, Money::currency($currency), $amount, false);
    }

    /** @param ?array{bps:int,fixed_minor:int,fixed_currency:string} $row */
    private function quoteFromRateRow(?array $row, string $currency, int $amount, bool $capToAmount): int
    {
        if (!$row) {
            return 0;
        }
        $fixed = (int) $row['fixed_minor'];
        $fixedCurrency = (string) ($row['fixed_currency'] ?? $currency);
        if ($fixed && $fixedCurrency !== '' && $fixedCurrency !== $currency) {
            $rate = (new Treasury($this->db))->rate($fixedCurrency, $currency);
            Team::check(!empty($rate['rate']), '固定费用暂无有效折算汇率');
            $numerator = $currency === 'JPY' ? 1 : 100;
            $denominator = $fixedCurrency === 'JPY' ? 1 : 100;
            $fixed = (int) $this->db->one('SELECT ROUND(CAST(? AS DECIMAL(24,0))*CAST(? AS DECIMAL(20,10))*? / ?) AS total', [$fixed, $rate['rate'], $numerator, $denominator])['total'];
        }
        $total = $fixed + intdiv($amount * (int) $row['bps'] + 9999, 10000);
        if ($capToAmount) {
            Team::check($total >= 0 && $total <= $amount, '手续费超过交易金额');
        } elseif ($total < 0) {
            return 0;
        }

        return $total;
    }

    /** @return ?array{bps:int,fixed_minor:int,fixed_currency:string} */
    private function channelCostRowAt(int $channel, int $method, string $currency, string $asOfUtc): ?array
    {
        $currency = Money::currency($currency);
        $row = $this->db->one(
            'SELECT bps,fixed_minor,fixed_currency FROM fizzpay_channel_cost WHERE channel_id=? AND method_id=? AND currency=? AND starts_at<=? ORDER BY starts_at DESC,id DESC LIMIT 1',
            [$channel, $method, $currency, $asOfUtc],
        );
        if ($row) {
            return $row;
        }

        return $this->db->one(
            'SELECT bps,fixed_minor,fixed_currency FROM fizzpay_channel_cost WHERE channel_id=? AND method_id=0 AND currency=? AND starts_at<=? ORDER BY starts_at DESC,id DESC LIMIT 1',
            [$channel, $currency, $asOfUtc],
        );
    }

    public function shopMethods(int $shop, bool $visibleOnly = false, bool $merchantPresentableOnly = false): array
    {
        $onlyVisible = $visibleOnly ? ' AND COALESCE(d.visible,1)=1' : '';
        $rows = $this->db->rows('SELECT m.*,COALESCE(d.visible,1) AS visible,COALESCE(d.sort_order,m.sort_order) AS merchant_sort FROM fizzpay_payment_method m LEFT JOIN fizzpay_shop_method_display d ON d.method_id=m.id AND d.shop_id=? WHERE m.active=1 AND EXISTS(SELECT 1 FROM fizzpay_plan_shop p JOIN fizzpay_plan_method pm ON pm.plan_id=p.plan_id WHERE p.shop_id=? AND pm.method_id=m.id)' . $onlyVisible . ' ORDER BY merchant_sort,m.id', [$shop,$shop]);
        if (!$merchantPresentableOnly) {
            return $rows;
        }

        return array_values(array_filter($rows, static fn (array $method): bool => self::merchantPresentableMethod($method)));
    }

    /**
     * 商户可路由渠道按集成形态汇总（等价于模拟路由：商户 + 方式不限制 + 形态/币种/国家/金额不限制）。
     *
     * @return list<array{
     *     flow: string,
     *     flow_default: bool,
     *     countries: list<string>,
     *     country_open: bool,
     *     currencies: list<string>,
     *     amount_min: int|null,
     *     amount_max: int|null,
     *     amount_max_open: bool,
     *     fees: list<array{method_id:int,currency:string,bps:int,fixed_minor:int,fixed_currency:string}>,
     *     payer_fields: list<string>,
     *     document_types: list<string>,
     *     method_ids: list<int>
     * }>
     */
    public function shopFlowSummaries(int $shop, string $kind = ''): array
    {
        $methods = $this->shopMethods($shop, false, true);
        if ($kind !== '') {
            $kind = strtoupper($kind);
            $methods = array_values(array_filter($methods, static fn (array $method): bool => strtoupper((string) ($method['kind'] ?? '')) === $kind));
        }
        $feeSummary = $this->shopMethodFeeSummary($shop);
        $groups = [];
        foreach ($methods as $method) {
            $mid = (int) $method['id'];
            $defaultFlow = (string) ($method['default_flow'] ?? '');
            foreach ($this->simulateMethod($shop, $mid, '', '', '', 0) as $row) {
                if (($row['match'] ?? '') !== '候选') {
                    continue;
                }
                $flow = (string) ($row['flow'] ?? '');
                if ($flow === '' || $flow === self::FLOW_DEV_MOCK) {
                    continue;
                }
                if (!isset($groups[$flow])) {
                    $groups[$flow] = [
                        'flow' => $flow,
                        'flow_default' => false,
                        'countries' => [],
                        'country_open' => false,
                        'currencies' => [],
                        'amount_min' => null,
                        'amount_max' => null,
                        'amount_max_open' => false,
                        'method_ids' => [],
                        'payer_fields' => [],
                        'document_types' => [],
                        'fees' => [],
                    ];
                }
                $group = &$groups[$flow];
                if ($defaultFlow !== '' && $defaultFlow === $flow) {
                    $group['flow_default'] = true;
                }
                if (!in_array($mid, $group['method_ids'], true)) {
                    $group['method_ids'][] = $mid;
                }
                $capCountry = strtoupper(trim((string) ($row['country'] ?? '')));
                if ($capCountry === '') {
                    $group['country_open'] = true;
                } elseif (!in_array($capCountry, $group['countries'], true)) {
                    $group['countries'][] = $capCountry;
                }
                $capCurrency = trim((string) ($row['currency'] ?? ''));
                if ($capCurrency !== '' && !in_array($capCurrency, $group['currencies'], true)) {
                    $group['currencies'][] = $capCurrency;
                }
                $minimum = (int) ($row['minimum'] ?? 1);
                $group['amount_min'] = $group['amount_min'] === null ? $minimum : min($group['amount_min'], $minimum);
                $maximum = $row['maximum'] ?? null;
                if ($maximum === null || $maximum === '') {
                    $group['amount_max_open'] = true;
                } else {
                    $maximum = (int) $maximum;
                    $group['amount_max'] = $group['amount_max'] === null ? $maximum : max($group['amount_max'], $maximum);
                }
                $methodFields = json_decode($method['required_fields'] ?? '[]', true) ?: [];
                $methodDocuments = json_decode($method['documents'] ?? '[]', true) ?: [];
                $group['payer_fields'] = self::mergeRequirementLists($group['payer_fields'], $methodFields);
                $group['document_types'] = self::mergeRequirementLists($group['document_types'], $methodDocuments);
                $channelFields = json_decode($row['channel_required_fields'] ?? '[]', true) ?: [];
                $channelDocuments = json_decode($row['channel_documents'] ?? '[]', true) ?: [];
                $group['payer_fields'] = self::mergeRequirementLists($group['payer_fields'], $channelFields);
                $group['document_types'] = self::mergeRequirementLists($group['document_types'], $channelDocuments);
                unset($group);
            }
        }
        foreach ($groups as &$group) {
            [$group['payer_fields'], $group['document_types']] = self::finalizePayerPolicy($group['payer_fields'], $group['document_types']);
            sort($group['countries']);
            sort($group['currencies']);
            sort($group['method_ids']);
            $seen = [];
            $routableCurrencies = $group['currencies'];
            foreach ($group['method_ids'] as $methodId) {
                $pricingList = $routableCurrencies !== [] ? $routableCurrencies : array_map(
                    static fn (array $row): string => trim((string) ($row['currency'] ?? '')),
                    $feeSummary[$methodId] ?? []
                );
                foreach ($pricingList as $pricing) {
                    if ($pricing === '') {
                        continue;
                    }
                    $fee = null;
                    foreach ($feeSummary[$methodId] ?? [] as $candidate) {
                        if ((string) $candidate['currency'] === $pricing) {
                            $fee = $candidate;
                            break;
                        }
                    }
                    $fee ??= $this->resolveShopMethodFeeRow($shop, $methodId, $pricing);
                    if ($fee === null) {
                        continue;
                    }
                    $key = $pricing . ':' . $fee['bps'] . ':' . $fee['fixed_minor'] . ':' . $fee['fixed_currency'];
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                    $group['fees'][] = $fee;
                }
            }
        }
        unset($group);
        $out = array_values($groups);
        usort($out, static function (array $a, array $b): int {
            $rank = static fn (array $row): int => $row['flow_default'] ? 0 : 1;
            $byDefault = $rank($a) <=> $rank($b);
            if ($byDefault !== 0) {
                return $byDefault;
            }

            return strcmp(self::flowLabel($a['flow']), self::flowLabel($b['flow']));
        });

        return $out;
    }

    /** @return array<int, list<array{method_id:int,currency:string,bps:int,fixed_minor:int,fixed_currency:string}>> */
    public function shopMethodFeeSummary(int $shop): array
    {
        $rows = $this->db->rows(
            'SELECT method_id,currency,bps,fixed_minor,fixed_currency FROM fizzpay_shop_fee WHERE shop_id=? AND channel_id=0 AND starts_at<=UTC_TIMESTAMP() ORDER BY method_id,currency,starts_at DESC,id DESC',
            [$shop]
        );
        $seen = [];
        $out = [];
        foreach ($rows as $row) {
            $key = (int) $row['method_id'] . ':' . $row['currency'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $mid = (int) $row['method_id'];
            $out[$mid] ??= [];
            $out[$mid][] = $row;
        }

        return $out;
    }

    /** @param array{bps:int,fixed_minor:int,fixed_currency:string,currency:string} $fee */
    public static function formatMerchantFeeLine(array $fee): string
    {
        $parts = [];
        $bps = (int) $fee['bps'];
        if ($bps > 0) {
            $rate = $bps / 100;
            $parts[] = rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.') . '%';
        }
        $fixed = (int) $fee['fixed_minor'];
        if ($fixed > 0) {
            $parts[] = '固定 ' . Money::display($fixed, $fee['fixed_currency']);
        }
        $body = $parts !== [] ? implode(' + ', $parts) : '免费';
        $pricing = (string) $fee['currency'];

        return $body . '（计价 ' . $pricing . '）';
    }

    /** @param list<array{bps:int,fixed_minor:int,fixed_currency:string,currency:string}> $fees */
    public static function formatMerchantFeeCurrencyLines(array $fees): array
    {
        if ($fees === []) {
            return [];
        }
        /** @var array<string, array{bps:int,fixed_minor:int,fixed_currency:string}> $byPricing */
        $byPricing = [];
        foreach ($fees as $fee) {
            $pricing = (string) $fee['currency'];
            if ($pricing === '') {
                continue;
            }
            $byPricing[$pricing] ??= ['bps' => 0, 'fixed_minor' => 0, 'fixed_currency' => (string) $fee['fixed_currency']];
            $byPricing[$pricing]['bps'] = max($byPricing[$pricing]['bps'], (int) $fee['bps']);
            $fixed = (int) $fee['fixed_minor'];
            if ($fixed > $byPricing[$pricing]['fixed_minor']) {
                $byPricing[$pricing]['fixed_minor'] = $fixed;
                $byPricing[$pricing]['fixed_currency'] = (string) $fee['fixed_currency'];
            }
        }
        ksort($byPricing);
        $lines = [];
        foreach ($byPricing as $pricing => $agg) {
            $parts = [];
            if ($agg['bps'] > 0) {
                $rate = $agg['bps'] / 100;
                $parts[] = rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.') . '%';
            }
            if ($agg['fixed_minor'] > 0) {
                $parts[] = '固定 ' . Money::display($agg['fixed_minor'], $agg['fixed_currency']);
            }
            $body = $parts !== [] ? implode('，', $parts) : '免费';
            $lines[] = $pricing . '：' . $body;
        }

        return $lines;
    }

    /** @param array{bps:int,fixed_minor:int,fixed_currency:string} $fee */
    public static function formatMerchantFeeRateBody(array $fee): string
    {
        $parts = [];
        $bps = (int) $fee['bps'];
        if ($bps > 0) {
            $rate = $bps / 100;
            $parts[] = rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.') . '%';
        }
        $fixed = (int) $fee['fixed_minor'];
        if ($fixed > 0) {
            $parts[] = '固定 ' . Money::display($fixed, $fee['fixed_currency']);
        }

        return $parts !== [] ? implode(' + ', $parts) : '免费';
    }

    public function display(int $shop, array $actor, int $method, bool $visible, int $sort): void
    {
        Team::check($sort >= 0 && $sort <= 100000, '排序值不合法');
        $this->db->tx(function () use ($shop,$actor,$method,$visible,$sort): void {
            $this->db->lockMerchantRight($shop, (int) $actor['user_id'], (int) $actor['version'], 'methods');
            Team::check(in_array($method, array_map('intval',array_column($this->shopMethods($shop),'id')), true), '只能修改本店已开通的支付方式');
            $this->db->rows('INSERT INTO fizzpay_shop_method_display(shop_id,method_id,visible,sort_order) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE visible=?,sort_order=?', [$shop,$method,(int) $visible,$sort,(int) $visible,$sort]);
        });
    }

    public function rates(): array
    {
        return $this->db->rows('SELECT * FROM fizzpay_fx_rate ORDER BY effective_at DESC,id DESC LIMIT 100');
    }

    public function saveRate(array $data): void
    {
        $sell = Money::currency($data['sell'] ?? null);
        $buy = Money::currency($data['buy'] ?? null);
        $rate = self::text($data,'rate',21);
        Team::check($sell !== $buy && preg_match('/^\d{1,8}(\.\d{1,10})?$/D',$rate) && (float) $rate > 0, '需输入两个不同币种及正汇率');
        $fee = self::integer($data,'fee_bps',0,9999);
        $text = self::text($data,'effective_at',16,false);
        $when = $text !== '' ? \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$text,new \DateTimeZone('UTC')) : null;
        Team::check($text === '' || ($when && $when->format('Y-m-d\TH:i') === $text), '请输入有效 UTC 生效时间');
        $stamp = $when ? $when->format('Y-m-d H:i:s') : gmdate('Y-m-d H:i:s');
        Team::check(!$this->db->one('SELECT id FROM fizzpay_fx_rate WHERE sell_currency=? AND buy_currency=? AND effective_at=?', [$sell,$buy,$stamp]), '该生效时刻已有汇率');
        $this->db->rows('INSERT INTO fizzpay_fx_rate(sell_currency,buy_currency,rate,fee_bps,effective_at) VALUES(?,?,?,?,?)', [$sell,$buy,$rate,$fee,$stamp]);
    }

    private static function ratePercentToBps(array $data): int
    {
        if (($data['rate_percent'] ?? '') !== '') {
            $rate = filter_var($data['rate_percent'], FILTER_VALIDATE_FLOAT);
            Team::check($rate !== false && $rate >= 0 && $rate <= 100, '比例须在 0–100 之间');

            return (int) round($rate * 100);
        }
        if (($data['bps'] ?? '') !== '') {
            return self::integer($data, 'bps', 0, 10000);
        }

        return 0;
    }

    private static function json(array $values): string { return json_encode($values, JSON_THROW_ON_ERROR); }

    private static function text(array $data, string $key, int $limit = 120, bool $required = true): string
    {
        $value = $data[$key] ?? '';
        Team::check(is_string($value) && mb_strlen(trim($value)) <= $limit && (!$required || trim($value) !== ''), '请核对字段 ' . $key);
        return trim($value);
    }

    private static function code(array $data, string $key, int $limit): string
    {
        $value = strtolower(self::text($data,$key,$limit));
        Team::check((bool) preg_match('/^[a-z][a-z0-9_-]*$/D',$value), '代码只可使用字母、数字、下划线和连字符');
        return $value;
    }

    private static function codes(mixed $value, int $len): array
    {
        if (is_array($value)) {
            $list = array_values(array_unique(array_filter(array_map(static fn ($item): string => strtoupper(trim((string) $item)), $value))));
        } elseif (is_string($value)) {
            $list = array_values(array_unique(array_filter(preg_split('/[\s,，]+/u', strtoupper(trim($value))))));
        } else {
            $list = [];
        }
        foreach ($list as $code) {
            Team::check(ctype_alpha($code) && ($len === 3 ? strlen($code) >= 3 && strlen($code) <= 8 : strlen($code) === 2), '国家或币种代码无效');
        }
        return $list;
    }

    /**
     * 商户 OpenAPI 调试默认：取第一条真实「候选」渠道路由（与模拟路由一致）。
     *
     * @return array{flow:string,currency:string,country:string,amount:int,chain?:string,method_code?:string,payerFields?:list<string>,documentTypes?:list<string>}
     */
    public function routablePayinDefaults(int $shop): array
    {
        $fallback = [
            'flow' => self::FLOW_PAYMENT_INFO,
            'currency' => 'USDT',
            'country' => '',
            'amount' => 100,
            'chain' => 'TRX',
        ];
        if ($shop <= 0) {
            return $fallback;
        }
        $candidates = [];
        foreach ($this->shopMethods($shop, false, true) as $method) {
            $mid = (int) ($method['id'] ?? 0);
            $defaultFlow = trim((string) ($method['default_flow'] ?? ''));
            foreach ($this->simulateMethod($shop, $mid, '', '', '', 0) as $row) {
                if (($row['match'] ?? '') !== '候选') {
                    continue;
                }
                $flow = trim((string) ($row['flow'] ?? ''));
                if ($flow === '' || $flow === self::FLOW_DEV_MOCK) {
                    continue;
                }
                $candidates[] = [
                    'row' => $row,
                    'method' => $method,
                    'default_flow' => $defaultFlow === $flow,
                    'method_code' => (string) ($method['code'] ?? ''),
                ];
            }
        }
        if ($candidates === []) {
            return $fallback;
        }
        usort($candidates, static function (array $a, array $b): int {
            if ($a['default_flow'] !== $b['default_flow']) {
                return $a['default_flow'] ? -1 : 1;
            }
            $pa = (int) ($a['row']['priority'] ?? 99999);
            $pb = (int) ($b['row']['priority'] ?? 99999);
            if ($pa !== $pb) {
                return $pa <=> $pb;
            }

            return (int) ($a['row']['id'] ?? 0) <=> (int) ($b['row']['id'] ?? 0);
        });
        $pick = $candidates[0]['row'];
        $pickedMethod = $candidates[0]['method'];
        $flow = trim((string) ($pick['flow'] ?? self::FLOW_PAYMENT_INFO));
        $currency = strtoupper(trim((string) ($pick['currency'] ?? '')));
        if ($currency === '') {
            $currency = 'USDT';
        }
        $country = strtoupper(trim((string) ($pick['country'] ?? '')));
        $minimum = (int) ($pick['minimum'] ?? 1);
        $amount = max(100, $minimum > 0 ? $minimum : 100);
        $out = [
            'flow' => $flow,
            'currency' => $currency,
            'country' => $country,
            'amount' => $amount,
            'method_code' => $candidates[0]['method_code'],
        ];
        if ($flow === self::FLOW_PAYMENT_INFO) {
            $chain = self::inferPayinChainForCurrency($currency);
            if ($chain !== '') {
                $out['chain'] = $chain;
            }
        }
        $methodFields = json_decode($pickedMethod['required_fields'] ?? '[]', true) ?: [];
        $methodDocuments = json_decode($pickedMethod['documents'] ?? '[]', true) ?: [];
        $channelFields = json_decode($pick['channel_required_fields'] ?? '[]', true) ?: [];
        $channelDocuments = json_decode($pick['channel_documents'] ?? '[]', true) ?: [];
        [$out['payerFields'], $out['documentTypes']] = self::finalizePayerPolicy(
            self::mergeRequirementLists($methodFields, $channelFields),
            self::mergeRequirementLists($methodDocuments, $channelDocuments),
        );

        return $out;
    }

    /**
     * @return array{currency:string,amount:int,chain:string,type:string}
     */
    public function routablePayoutDefaults(int $shop): array
    {
        $fallback = [
            'currency' => 'USDT',
            'amount' => 100,
            'chain' => 'TRX',
            'type' => 'onchain',
        ];
        if ($shop <= 0) {
            return $fallback;
        }
        foreach ($this->shopMethods($shop, false, true) as $method) {
            if (strtoupper((string) ($method['kind'] ?? '')) !== 'PAYOUT') {
                continue;
            }
            $mid = (int) ($method['id'] ?? 0);
            foreach ($this->simulateMethod($shop, $mid, 'payout', '', '', 0) as $row) {
                if (($row['match'] ?? '') !== '候选') {
                    continue;
                }
                $currency = strtoupper(trim((string) ($row['currency'] ?? 'USDT')));
                if ($currency === '') {
                    $currency = 'USDT';
                }
                $minimum = (int) ($row['minimum'] ?? 1);
                $amount = max(100, $minimum > 0 ? $minimum : 100);

                return [
                    'currency' => $currency,
                    'amount' => $amount,
                    'chain' => self::inferPayinChainForCurrency($currency),
                    'type' => 'onchain',
                ];
            }
        }

        return $fallback;
    }

    /** @return list<string> */
    public static function depositChainsForCurrency(string $currency): array
    {
        $currency = strtoupper(trim($currency));
        $dedicated = match ($currency) {
            'BTC' => ['BTC'],
            'ETH' => ['ETH'],
            'TRX' => ['TRX'],
            'MATIC' => ['POLYGON'],
            default => null,
        };
        if ($dedicated !== null) {
            return $dedicated;
        }
        $chains = [];
        foreach (Treasury::ONCHAIN_NETWORKS as $code => $meta) {
            if (in_array($currency, $meta['currencies'], true)) {
                $chains[] = $code;
            }
        }

        return $chains;
    }

    private static function inferPayinChainForCurrency(string $currency): string
    {
        $currency = strtoupper(trim($currency));
        if ($currency === 'MATIC') {
            return 'POLYGON';
        }
        $native = ['BTC', 'ETH', 'TRX', 'BNB', 'SOL', 'AVAX', 'ARB', 'OP'];
        if (in_array($currency, $native, true)) {
            return $currency;
        }
        if ($currency === 'USDT' || $currency === 'USDC') {
            return 'TRX';
        }

        return '';
    }

    private static function list(mixed $value, array $allowed): array
    {
        Team::check(is_array($value) && !array_diff($value,$allowed), '存在无效的枚举选项');
        return array_values(array_unique($value));
    }

    private static function integer(array $data, string $key, int $min, int $max): int
    {
        $value = filter_var($data[$key] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>$min,'max_range'=>$max]]);
        Team::check($value !== false, '请核对数字字段 ' . $key);
        return $value;
    }
}
