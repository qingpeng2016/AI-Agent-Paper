<?php

declare(strict_types=1);

namespace app\fizzpayadmin\controller;

use app\fizzpay\service\Database;
use app\fizzpay\service\Money;
use app\fizzpay\service\PaymentConfiguration as Config;
use app\fizzpay\service\Team;
use DomainException;

class Configuration extends Page
{
    public const PAGES = ['methods'=>'支付配置','plans'=>'商户配置','channels'=>'渠道配置','routing'=>'模拟路由'];

    /**
     * 渠道配置
     * @auth true
     * @menu true
     */
    public function channels() { return $this->configure('channels'); }

    /**
     * 商户配置
     * @auth true
     * @menu true
     */
    public function plans() { return $this->configure('plans'); }

    /**
     * 支付配置
     * @auth true
     * @menu true
     */
    public function methods() { return $this->configure('methods'); }

    /** 汇率管理已由市场汇率替代 */
    public function rates()
    {
        $this->redirect('/fizzpayadmin/market_rate/index.html?panel=1', 302);
    }

    /**
     * 模拟路由
     * @auth true
     * @menu true
     */
    public function routing() { return $this->configure('routing'); }

    private function configure(string $page)
    {
        $node = 'fizzpayadmin/configuration/' . $page;
        $actor = $this->requireNode($node);
        $id = (int) $this->request->get('id',0);
        if ($page === 'routing') {
            $id = 0;
        }
        if ($page === 'methods' && $id && $this->request->isGet() && !$this->request->get('saved') && !$this->request->get('edit')) {
            return $this->redirect('/fizzpayadmin/configuration/methods.html?' . http_build_query(['panel' => '1', 'id' => 0, 'edit' => $id]), 302);
        }
        $title = self::PAGES[$page];
        if ($this->request->get('panel') !== '1') return $this->panel($title, $node, ['id'=>$id]);
        $team = new Team(Database::connect());
        $config = new Config($team);
        $csrf = $this->csrf();
        $url = static fn (array $p = []): string => '/fizzpayadmin/configuration/' . $page . '.html?' . http_build_query($p + ['panel'=>'1','id'=>$id]);
        $error = '';
        $notice = match ($this->request->get('saved')) {
            'fee' => '费率模板已保存，并已同步到全部订阅商户。',
            'fee_deleted' => '费率模板已删除，并已移除订阅商户上由方案同步的对应通用费率。',
            'subscriptions' => '商户订阅已更新。',
            '1' => '配置已保存。',
            default => '',
        };
        $preview = $simulation = [];
        $post = [];
        if ($this->request->isPost()) {
            try {
                $post = $this->request->post();
                Team::check(is_string($post['csrf'] ?? null) && hash_equals($csrf,$post['csrf']), '页面已过期，请刷新后重试');
                $operation = $post['op'] ?? '';
                if ($page === 'routing' && $operation === 'simulate') {
                    $currencyRaw = trim((string) ($post['currency'] ?? ''));
                    $currency = $currencyRaw === '' ? '' : Money::currency($currencyRaw);
                    $simulation = $config->simulate(
                        (int) ($post['shop'] ?? 0),
                        (int) ($post['method_id'] ?? 0),
                        (string) ($post['flow'] ?? ''),
                        $currency,
                        strtoupper(trim((string) ($post['country'] ?? ''))),
                        max(0, (int) trim((string) ($post['minor'] ?? '')))
                    );
                } else {
                    $target = $id;
                    switch ($page . ':' . (is_string($operation) ? $operation : '')) {
                        case 'methods:save': $config->saveMethod((int) ($post['method_id'] ?? $id), $post); break;
                        case 'methods:toggle': $config->toggleMethod((int) ($post['method_id'] ?? $id), ($post['active'] ?? '') === '1'); break;
                        case 'methods:category': $config->saveCategory($post, is_string($post['previous_code'] ?? null) ? $post['previous_code'] : null); $target = 0; break;
                        case 'methods:category_delete': $config->deleteCategory((string) ($post['code'] ?? '')); $target = 0; break;
                        case 'channels:save': $config->saveChannel($id,$post); break;
                        case 'channels:state':
                            $channelId = (int) ($post['channel_id'] ?? $id);
                            Team::check($channelId > 0, '未指定渠道');
                            $config->setChannelState($channelId, ($post['active'] ?? '') === '1');
                            if ($id === 0) {
                                $target = 0;
                            }
                            break;
                        case 'channels:capability': $config->saveCapability($id,$post); break;
                        case 'channels:capability_update': $config->updateCapability($id,$post); break;
                        case 'channels:capability_row': $config->updateCapabilityAmount($id, (int) ($post['capability_id'] ?? 0), $post); break;
                        case 'channels:capability_remove': $config->removeCapability($id, (int) ($post['capability_id'] ?? 0)); break;
                        case 'channels:assign':
                            $assigned = ($post['assigned'] ?? '') === '1';
                            if ($assigned) {
                                $shops = array_values(array_unique(array_map('intval', (array) ($post['shop_ids'] ?? []))));
                                if (!$shops && (int) ($post['shop'] ?? 0)) {
                                    $shops = [(int) $post['shop']];
                                }
                                Team::check($shops !== [], '请选择商户');
                                foreach ($shops as $shop) {
                                    $config->assign($id, $shop, true);
                                }
                            } else {
                                $config->assign($id, (int) ($post['shop'] ?? 0), false);
                            }
                            break;
                        case 'channels:upstream_probe':
                            Team::check($id > 0, '请选择渠道');
                            $probeParams = [];
                            if (is_string($post['probe_params'] ?? null) && $post['probe_params'] !== '') {
                                $decoded = json_decode($post['probe_params'], true);
                                $probeParams = is_array($decoded) ? $decoded : [];
                            }
                            return json($config->runChannelUpstreamProbe($id, (string) ($post['probe_op'] ?? ''), $probeParams));
                        case 'channels:upstream_probe_curl':
                            Team::check($id > 0, '请选择渠道');
                            $probeParams = [];
                            if (is_string($post['probe_params'] ?? null) && $post['probe_params'] !== '') {
                                $decoded = json_decode($post['probe_params'], true);
                                $probeParams = is_array($decoded) ? $decoded : [];
                            }
                            try {
                                $preview = $config->previewChannelUpstreamProbeCurl($id, (string) ($post['probe_op'] ?? ''), $probeParams);

                                return json(['ok' => true, 'curl' => $preview['curl'], 'effectiveParams' => $preview['effectiveParams']]);
                            } catch (DomainException $e) {
                                return json(['ok' => false, 'error' => $e->getMessage(), 'curl' => '', 'effectiveParams' => new \stdClass()]);
                            } catch (\Throwable $e) {
                                return json(['ok' => false, 'error' => $e->getMessage(), 'curl' => '', 'effectiveParams' => new \stdClass()]);
                            }
                        case 'plans:save': $target = $config->savePlan($id,$post); break;
                        case 'plans:delete': $config->deletePlan($id); $target=0; break;
                        case 'plans:subscriptions': $config->subscriptions($id, $post['merchant_codes'] ?? '', ($post['action'] ?? '') === 'subscribe'); break;
                        case 'plans:fee': $config->saveFee($id,$post); break;
                        case 'plans:fee_delete': $config->deleteFee($id, (int) ($post['fee_id'] ?? 0)); break;
                        default: abort(400,'未知配置操作');
                    }
                    $team->audit($actor,0,'运营配置',$page . ' · ' . $operation . ' #' . $target);
                    $saved = match ($operation) {
                        'fee' => 'fee',
                        'fee_delete' => 'fee_deleted',
                        'subscriptions' => 'subscriptions',
                        default => '1',
                    };
                    $redirect = $url(['id' => $target, 'saved' => $saved]);
                    if ($page === 'plans' && in_array($operation, ['fee', 'fee_delete'], true)) {
                        $redirect .= '#plan-fees';
                    }
                    if ($page === 'plans' && $operation === 'subscriptions') {
                        $redirect .= '#plan-subscribers';
                    }
                    if ($page === 'channels' && in_array($operation, ['capability', 'capability_update', 'capability_row', 'capability_remove'], true)) {
                        $redirect .= '#channel-capabilities';
                    }
                    if ($page === 'channels' && $operation === 'assign') {
                        $redirect .= '#channel-assignments';
                    }
                    if ($page === 'methods') {
                        $tab = match ($operation) {
                            'category', 'category_delete' => 'categories',
                            'save' => strtoupper((string) ($post['kind'] ?? 'PAYIN')) === 'PAYOUT' ? 'payout' : 'payin',
                            'toggle' => (function () use ($team, $post): string {
                                $mid = (int) ($post['method_id'] ?? 0);
                                $row = $mid ? $team->one('SELECT kind FROM fizzpay_payment_method WHERE id=?', [$mid]) : null;

                                return ($row['kind'] ?? 'PAYIN') === 'PAYOUT' ? 'payout' : 'payin';
                            })(),
                            default => 'payin',
                        };
                        $redirect = $url(['id' => 0, 'saved' => $saved, 'tab' => $tab]);
                    }
                    $this->redirect($redirect, 303);
                }
            } catch (DomainException $exception) {
                $error = $exception->getMessage();
            }
        }
        $methods = $config->methods();
        $choices = array_column($team->rows('SELECT id,CONCAT(name," · ",code) AS label FROM team_shop ORDER BY id'), 'label', 'id');
        $merchantCodeOptions = array_column($team->rows('SELECT code,CONCAT(name," · ",code) AS label FROM team_shop ORDER BY id'), 'label', 'code');
        $rows = match ($page) {
            'methods' => $methods,
            'channels' => $config->channels(),
            'plans' => $config->plans(),
            'routing' => [],
            default => [],
        };
        $editMethodId = $page === 'methods' ? (int) ($post['method_id'] ?? $id) : 0;
        if ($page === 'methods' && ($error !== '' && ($post['op'] ?? '') === 'save') && $editMethodId) {
            $record = (array_column($rows, null, 'id')[$editMethodId] ?? []);
        } else {
            $record = $id ? (array_column($rows, null, 'id')[$id] ?? []) : [];
        }
        if ($page === 'channels' && $id) {
            $record = $config->channelForAdmin($id) ?: $record;
        }
        $channelTab = 'detail';
        $upstreamProbeSupported = false;
        $upstreamProbeOperations = [];
        $gateAccountSupported = false;
        $gateAccount = null;
        $upstreamAdapters = $page === 'channels' ? $config->channelSelectableUpstreamAdapters() : [];
        if ($page === 'channels' && $id && $record) {
            $requestedTab = strtolower((string) $this->request->get('tab', ''));
            $adapterCode = (string) ($record['adapter_code'] ?? '');
            if ($adapterCode === '') {
                $adapterCode = \app\fizzpay\upstream\UpstreamProbeRegistry::adapterCodeFromProvider((string) ($record['provider'] ?? ''));
            }
            $upstreamProbeSupported = \app\fizzpay\upstream\UpstreamProbeRegistry::supportsAdapter($adapterCode);
            if ($upstreamProbeSupported) {
                $upstreamProbeOperations = \app\fizzpay\upstream\UpstreamProbeRegistry::operationsForAdapter($adapterCode);
            }
            $gateAccountSupported = $adapterCode === \app\fizzpay\upstream\UpstreamProbeRegistry::ADAPTER_GATE_OPENPLATFORM
                || strtolower((string) ($record['provider'] ?? '')) === 'gate';
            if ($requestedTab === 'openapi' && $upstreamProbeSupported) {
                $channelTab = 'openapi';
            } elseif ($requestedTab === 'account' && $gateAccountSupported) {
                $channelTab = 'account';
                if ((string) $this->request->get('account_fragment', '') === '1') {
                    $gateAccount = (new \app\fizzpay\upstream\gate\GateAccountSnapshot())->load(
                        $record,
                        (string) $this->request->get('start', ''),
                        (string) $this->request->get('end', ''),
                        max(1, (int) $this->request->get('page', 1)),
                    );

                    return $this->renderGateAccountFragment((int) $id, $url, $gateAccount);
                }
            }
        }
        if ($id && !$record && !in_array($page, ['methods', 'routing'], true)) abort(404,'未找到配置记录');
        $openMethodId = $page === 'methods' ? (($error !== '' && ($post['op'] ?? '') === 'save' && $editMethodId) ? $editMethodId : (int) $this->request->get('edit', 0)) : 0;
        $methodNames = [];
        foreach ($methods as $method) {
            $methodNames[(int) $method['id']] = Config::methodDisplayLabel($method);
        }
        if ($page === 'plans' && $this->request->get('file') === 'json') {
            if (!$record) abort(404,'请选择方案');
            $export = ['plan'=>$record,'methods'=>$config->planMethods($id),'templates'=>$config->templates($id)];
            return response(json_encode($export, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))->header(['Content-Type'=>'application/json; charset=UTF-8','Content-Disposition'=>'attachment; filename="payment-plan-' . $id . '.json"']);
        }
        $details = match ($page) {
            'channels' => [
                'capabilities' => $id ? $config->capabilities($id) : [],
                'assignments' => $id ? $config->assignments($id) : [],
                'upstreamPlatform' => $id ? $config->upstreamPlatform(strtolower((string) (($record['adapter_family'] ?? '') !== '' ? $record['adapter_family'] : ($record['provider'] ?? '')))) : [],
            ],
            'plans' => [
                'subscribers' => $id ? $config->subscribers($id) : [],
                'planMethods' => $id ? $config->planMethods($id) : [],
                'templates' => $id ? $config->templates($id) : [],
                'merchantsOnOtherPlans' => $id ? $config->merchantCodesBoundOtherPlans($id) : [],
            ],
            default => [],
        };
        $categories = $page === 'methods' ? $config->categories() : [];
        $saved = (string) $this->request->get('saved', '');
        $shopMethodMap = [];
        $routingMethodOptions = [];
        $methodRoutingMeta = [];
        if ($page === 'routing') {
            foreach (array_keys($choices) as $shopId) {
                $sid = (int) $shopId;
                $shopMethodMap[$sid] = [];
                foreach ($config->shopMethods($sid) as $method) {
                    $shopMethodMap[$sid][(int) $method['id']] = Config::methodDisplayLabel($method);
                }
            }
            foreach ($methods as $method) {
                $methodRoutingMeta[(int) $method['id']] = [
                    'flows' => json_decode($method['flows'] ?? '[]', true) ?: [],
                    'currencies' => json_decode($method['currencies'] ?? '[]', true) ?: [],
                    'countries' => json_decode($method['countries'] ?? '[]', true) ?: [],
                ];
            }
            $selectedShop = (int) ($post['shop'] ?? 0);
            if ($selectedShop > 0) {
                $routingMethodOptions = $shopMethodMap[$selectedShop] ?? [];
            }
        }
        return $this->render('configuration/' . $page, compact('page','title','rows','id','record','url','csrf','error','notice','saved','methods','methodNames','choices','merchantCodeOptions','preview','simulation','post','categories','openMethodId','shopMethodMap','routingMethodOptions','methodRoutingMeta','channelTab','upstreamProbeSupported','upstreamProbeOperations','upstreamAdapters','gateAccountSupported','gateAccount') + $details);
    }

    /**
     * @param callable(array<string, mixed>): string $url
     * @param array<string, mixed> $gateAccount
     */
    private function renderGateAccountFragment(int $id, callable $url, array $gateAccount)
    {
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $account = $gateAccount;
        ob_start();
        require dirname(__DIR__) . '/view/configuration/channel_account.php';

        return response((string) ob_get_clean())->header([
            'Cache-Control' => 'no-store',
            'Content-Type' => 'text/html; charset=UTF-8',
            'X-Frame-Options' => 'SAMEORIGIN',
        ]);
    }
}
