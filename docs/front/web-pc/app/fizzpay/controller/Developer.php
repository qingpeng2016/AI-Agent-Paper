<?php

declare(strict_types=1);

namespace app\fizzpay\controller;

use app\fizzpay\service\Credentials;
use app\fizzpay\service\Database;
use app\fizzpay\service\Identity;
use app\fizzpay\service\PaymentConfiguration;
use app\fizzpay\service\SandboxApiDebugger;
use app\fizzpay\service\Team;
use DomainException;

class Developer extends MerchantPage
{
    public const PAGES = ['home'=>'开发者','methods'=>'支付能力','credentials'=>'API 凭证','webhook'=>'Webhook 配置','docs'=>'接口文档'];

    public static function canView(array $context, string $page): bool
    {
        $possible = match ($page) {
            'home' => ['docs','aes','rsa','webhook','methods'],
            'credentials' => ['aes','rsa','docs'],
            'methods' => ['methods','docs'],
            'webhook' => ['webhook'],
            'docs' => ['docs'],
            default => [],
        };
        return (bool) array_intersect($possible,$context['rights']);
    }

    /**
     * 商户开发者与接入
     * @menu true
     */
    public function index()
    {
        $page = $this->request->get('page','home');
        if (!is_string($page) || !isset(self::PAGES[$page])) abort(404);
        $team = new Team(Database::connect());
        $access = $this->merchantScope($team);
        $context = $access['context'];
        if (!self::canView($context,$page)) abort(403, '当前角色无权访问此页面。');
        $shop = (int) $context['shop_id'];
        $shopName = $context['shop'];
        $shopCode = $team->one('SELECT code FROM team_shop WHERE id=?', [$shop])['code'];
        $title = self::PAGES[$page];
        $platform = $access['platform'];
        $csrf = $access['csrf'];
        $actor = $access['user'];
        $rights = $context['rights'];
        $scope = $platform ? ['shop'=>$shop] : ['merchant'=>'1'];
        $url = static fn (array $p = []): string => '/fizzpay/developer/index.html?' . http_build_query($p + ['panel'=>'1','page'=>$page] + $scope);
        if ($this->request->get('panel') !== '1') return $this->frame($title,$url());
        $id = (int) $this->request->get('credential',0);
        $credentials = new Credentials($team);
        $config = new PaymentConfiguration($team);
        $error = $secret = '';
        $savedFlag = (string) $this->request->get('saved', '');
        $notice = match ($savedFlag) {
            '1' => '配置已保存。',
            'retried' => 'Webhook 通知重推成功（已标记为 DELIVERED）。',
            default => '',
        };
        if ($this->request->isPost()) {
            $rawPost = $this->request->post();
            if ($page === 'docs' && (($rawPost['op'] ?? '') === 'sandbox_debug' || str_contains(strtolower((string) $this->request->header('content-type', '')), 'application/json'))) {
                $payload = $rawPost;
                if (str_contains(strtolower((string) $this->request->header('content-type', '')), 'application/json')) {
                    $decodedJson = json_decode((string) $this->request->getInput(), true);
                    if (is_array($decodedJson)) {
                        $payload = $decodedJson;
                    }
                }
                if (($payload['op'] ?? '') === 'sandbox_debug') {
                    if ($platform) {
                        return json(['ok' => false, 'error' => '平台只读视角无法发起沙盒调试', 'httpStatus' => 0])->header(['Cache-Control' => 'no-store']);
                    }
                    try {
                        Team::check(is_string($payload['csrf'] ?? null) && hash_equals($csrf, $payload['csrf']), '页面已过期，请刷新后重试');
                        $credId = (int) ($payload['credential_id'] ?? $id);
                        $allItems = $credentials->list($shop);
                        $credItem = $credId ? (array_column($allItems, null, 'id')[$credId] ?? null) : null;
                        Team::check((bool) $credItem, '未找到对应的 API 凭证');
                        $activeRow = $team->one(
                            "SELECT k.key_id, k.encrypted_aes FROM fizzpay_key_version k JOIN fizzpay_credential c ON c.id=k.credential_id WHERE c.shop_id=? AND c.id=? AND k.state='ACTIVE' ORDER BY k.id DESC LIMIT 1",
                            [$shop, $credId]
                        );
                        $activeKeyId = (string) ($activeRow['key_id'] ?? '');
                        if (trim((string) ($payload['aes_key'] ?? '')) === '' && !empty($activeRow['encrypted_aes'])) {
                            $payload['aes_key'] = Identity::decrypt((string) $activeRow['encrypted_aes']);
                        }
                        $result = SandboxApiDebugger::execute(
                            $payload,
                            (string) $shopCode,
                            $activeKeyId,
                            !empty($credItem['payin']),
                            !empty($credItem['payout'])
                        );

                        return json($result)->header(['Cache-Control' => 'no-store']);
                    } catch (DomainException $exception) {
                        return json(['ok' => false, 'error' => $exception->getMessage(), 'httpStatus' => 0])->header(['Cache-Control' => 'no-store']);
                    }
                }
            }
            if ($platform) abort(403);
            try {
                $data = $rawPost;
                Team::check(is_string($data['csrf'] ?? null) && hash_equals($csrf,$data['csrf']), '页面已过期，请刷新');
                $operation = $data['op'] ?? '';
                switch ($page . ':' . (is_string($operation) ? $operation : '')) {
                    case 'credentials:create':
                    case 'webhook:create':
                        $created = $credentials->create($shop,$actor,$data);
                        $id = $created['id'];
                        $secret = $created['secret'];
                        break;
                    case 'credentials:save': $credentials->save($shop,$id,$actor,$data); break;
                    case 'credentials:delete': $credentials->remove($shop,$id,$actor); $id = 0; break;
                    case 'credentials:rotate':
                        $secret = $credentials->rotate($shop,$id,$actor,(string) ($data['type'] ?? ''),$data);
                        break;
                    case 'webhook:save':
                        $signing = $credentials->saveWebhook($shop, $id, $actor, $data);
                        if ($signing !== null && $signing !== '') {
                            $secret = $signing;
                        }
                        break;
                    case 'webhook:retry':
                        $eventId = trim((string) ($data['event_id'] ?? ''));
                        Team::check($eventId !== '', '缺少事件编号');
                        $ev = $team->one(
                            'SELECT e.event_id, e.destination, e.payload, e.signature, c.public_id FROM fizzpay_webhook_event e JOIN fizzpay_credential c ON c.id=e.credential_id WHERE e.event_id=? AND e.credential_id=? AND c.shop_id=?',
                            [$eventId, $id, $shop]
                        );
                        Team::check((bool) $ev, '未找到对应的 Webhook 通知记录');
                        $dest = (string) $ev['destination'];
                        Team::check((bool) preg_match('#^https?://#i', $dest), 'Webhook 目标地址无效');
                        $ch = curl_init($dest);
                        Team::check($ch !== false, '初始化推送请求失败');
                        curl_setopt_array($ch, [
                            CURLOPT_POST => true,
                            CURLOPT_POSTFIELDS => (string) $ev['payload'],
                            CURLOPT_HTTPHEADER => [
                                'Content-Type: application/json',
                                'X-Finconnectx-Credential-Id: ' . (string) $ev['public_id'],
                                'X-Finconnectx-Event-Id: ' . (string) $ev['event_id'],
                                'X-Finconnectx-Signature: ' . (string) $ev['signature'],
                            ],
                            CURLOPT_RETURNTRANSFER => true,
                            CURLOPT_FOLLOWLOCATION => false,
                            CURLOPT_PROXY => '',
                            CURLOPT_CONNECTTIMEOUT => 5,
                            CURLOPT_TIMEOUT => 8,
                        ]);
                        $respBody = curl_exec($ch);
                        $httpCode = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                        $curlErr = curl_error($ch);
                        curl_close($ch);
                        if ($respBody !== false && $httpCode >= 200 && $httpCode < 300) {
                            $team->rows("UPDATE fizzpay_webhook_event SET state='DELIVERED', attempts=attempts+1 WHERE event_id=?", [$eventId]);
                            $this->redirect($url(['credential' => $id, 'saved' => 'retried']), 303);
                        }
                        $team->rows('UPDATE fizzpay_webhook_event SET attempts=attempts+1, next_attempt_at=UTC_TIMESTAMP()+INTERVAL 60 SECOND WHERE event_id=?', [$eventId]);
                        throw new DomainException('重推失败' . ($httpCode > 0 ? '（HTTP ' . $httpCode . '）' : ($curlErr !== '' ? '（' . $curlErr . '）' : '')));
                    case 'methods:save': $config->display($shop,$actor,(int) ($data['method_id'] ?? 0),($data['visible'] ?? '') === '1',(int) ($data['sort'] ?? -1)); break;
                    default: abort(400);
                }
                if ($secret === '') $this->redirect($url(['credential'=>$id,'saved'=>'1']),303);
            } catch (DomainException $exception) {
                $error = $exception->getMessage();
            }
        }
        $items = in_array($page, ['credentials', 'webhook', 'docs'], true) ? $credentials->list($shop) : [];
        if (
            $this->request->isGet()
            && $id === 0
            && in_array($page, ['credentials', 'webhook', 'docs'], true)
            && $items !== []
        ) {
            return $this->redirect($url(['credential' => (int) $items[0]['id']]), 302);
        }
        $sandboxBaseUrl = SandboxApiDebugger::defaultBaseUrl();
        $item = $id ? (array_column($items, null, 'id')[$id] ?? []) : [];
        if ($id && !$item) abort(404,'未找到本商户凭证');
        $keys = $item ? $credentials->keys($shop,$id) : [];
        $methods = in_array($page, ['methods', 'docs'], true) ? $config->shopMethods($shop, false, true) : [];
        $methodsById = $methods !== [] ? array_column($methods, null, 'id') : [];
        $flowSummariesPayin = in_array($page, ['methods', 'docs'], true) ? $config->shopFlowSummaries($shop, 'PAYIN') : [];
        $flowSummariesPayout = in_array($page, ['methods', 'docs'], true) ? $config->shopFlowSummaries($shop, 'PAYOUT') : [];
        $payinRouteDefaults = in_array($page, ['methods', 'docs'], true)
            ? $config->routablePayinDefaults($shop)
            : ['currency' => 'USDT', 'flow' => PaymentConfiguration::FLOW_PAYMENT_INFO, 'amount' => 100];
        $defaultDebugCurrency = (string) ($payinRouteDefaults['currency'] ?? 'USDT');
        $apiRouteContext = [
            'payin' => $payinRouteDefaults,
            'payout' => in_array($page, ['methods', 'docs'], true)
                ? $config->routablePayoutDefaults($shop)
                : ['currency' => $defaultDebugCurrency, 'amount' => 100, 'chain' => 'TRX', 'type' => 'onchain'],
        ];
        $sandboxGroups = ($page === 'docs' && $item)
            ? SandboxApiDebugger::groupedForCredential(!empty($item['payin']), !empty($item['payout']), $defaultDebugCurrency, $apiRouteContext)
            : [];
        $webhookEvents = ($page === 'webhook' && $item)
            ? $team->rows(
                'SELECT e.event_id, e.event_type, e.destination, e.payload, e.state, e.attempts, e.created_at, o.trade_no, o.merchant_reference
                 FROM fizzpay_webhook_event e
                 LEFT JOIN fizzpay_order o ON o.id = e.order_id
                 WHERE e.credential_id = ?
                 ORDER BY e.id DESC LIMIT 50',
                [$id]
            )
            : [];
        $isOwner = !$platform && !empty($context['is_owner']);
        $visiblePages = array_filter(self::PAGES, static fn (string $name): bool => self::canView($context,$name), ARRAY_FILTER_USE_KEY);
        $escape = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        ob_start();
        require dirname(__DIR__) . '/view/layout/start.php';
        require dirname(__DIR__) . '/view/developer/index.php';
        require dirname(__DIR__) . '/view/layout/end.php';
        return response(ob_get_clean())->header(['Cache-Control'=>'no-store','X-Frame-Options'=>'SAMEORIGIN']);
    }
}
