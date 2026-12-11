<?php

declare(strict_types=1);

namespace app\fizzpayadmin\controller;

use app\fizzpay\service\Casebook;
use app\fizzpay\service\Database;
use app\fizzpay\service\Money;
use app\fizzpay\service\Team;
use DomainException;
use think\admin\service\AdminService;
use think\exception\HttpResponseException;

class Cases extends Page
{
    public const RECORD = 'fizzpayadmin/cases/record';

    /**
     * 平台争议
     * @auth true
     * @menu true
     */
    public function dispute() { return $this->listing('dispute','争议'); }

    /**
     * @deprecated 功能已下线
     * @auth true
     */
    public function late()
    {
        $this->redirect(sysuri('fizzpayadmin/cases/dispute', ['panel' => '1']), 303);
    }

    /**
     * 录入争议与裁决
     * @auth true
     */
    public function record()
    {
        $this->requireNode(self::RECORD);
        $this->redirect(sysuri('fizzpayadmin/cases/dispute'));
    }

    private function listing(string $page,string $title)
    {
        $node = 'fizzpayadmin/cases/' . $page;
        $actor = $this->requireNode($node);
        $shop = max(0,(int) $this->request->get('shop',0));
        if ($this->request->get('panel') !== '1') return $this->panel($title,$node,['shop'=>$shop]);
        $team = new Team(Database::connect());
        $cases = new Casebook($team);
        $csrf = $this->csrf();
        $operations = true;
        $canAccept = false;
        $canRecord = AdminService::check(self::RECORD);
        if ($page === 'dispute' && $this->request->isGet() && $this->request->get('lookup_orders') === '1') {
            return $this->jsonDisputeOrderLookup($team, $canRecord);
        }
        $state = (string) $this->request->get('state',$page==='late'?'PENDING':'');
        $trade = (string) $this->request->get('trade','');
        $number = max(1,min(10000,(int) $this->request->get('number',1)));
        $error = $this->pullFlashError();
        $saved = (string) $this->request->get('saved', '');
        $notice = match ($saved) {
            'audit' => '争议已完成，已按扣除金额结算，剩余冻结已退回可用余额。',
            'update' => '争议信息已更新。',
            'record' => '争议已录入，状态为待确认。',
            '1' => '处理结果已保存。',
            default => '',
        };
        $url = static fn (array $data=[]): string => '/fizzpayadmin/cases/' . $page . '.html?' . http_build_query($data + ['panel'=>'1','shop'=>$shop]);
        if ($this->request->isPost()) {
            try {
                $data = $this->request->post();
                Team::check(is_string($data['csrf'] ?? null) && hash_equals($csrf,$data['csrf']), '页面已过期');
                $operation = (string) ($data['op'] ?? '');
                $id = (int) ($data['id'] ?? 0);
                $savedFlag = '1';
                if ($page === 'dispute' && in_array($operation, ['record', 'update', 'audit'], true)) {
                    if (!$canRecord) {
                        abort(403, '当前平台角色无权录入或处理争议');
                    }
                    if ($operation === 'record') {
                        $files = $this->request->file('evidence_images');
                        if ($files && !is_array($files)) {
                            $files = [$files];
                        }
                        $cases->open($actor, $data, is_array($files) ? $files : []);
                        $savedFlag = 'record';
                    } elseif ($operation === 'update') {
                        $files = $this->request->file('evidence_images');
                        if ($files && !is_array($files)) {
                            $files = [$files];
                        }
                        $cases->updatePending($actor, $id, $data, is_array($files) ? $files : []);
                        $savedFlag = 'update';
                    } else {
                        $cases->audit($actor, $id);
                        $savedFlag = 'audit';
                    }
                } elseif ($page==='late' && in_array($operation,['refund','finish'],true)) {
                    $cases->finishLate($actor,$id,$operation,$data);
                } else { abort(400); }
                $this->redirect($url(['saved'=>$savedFlag ?? '1','state'=>$page==='late'?'':$state,'trade'=>$trade]),303);
            } catch (HttpResponseException $exception) {
                throw $exception;
            } catch (DomainException $exception) {
                $this->stashFlashError($exception->getMessage());
                $this->redirect($url(['state' => $state, 'trade' => $trade]), 303);
            } catch (\Throwable $exception) {
                $detail = trim($exception->getMessage());
                $this->stashFlashError($detail !== '' ? $detail : '操作失败，请稍后重试。');
                $this->redirect($url(['state' => $state, 'trade' => $trade]), 303);
            }
        }
        $result = $cases->listing($page,$shop,$state,$trade,$number);
        $shopChoices = array_column($team->rows('SELECT id,CONCAT(name," · ",code) AS label FROM team_shop ORDER BY id'), 'label','id');
        return $this->renderShared('cases/index',compact('title','page','shop','shopChoices','url','csrf','canRecord','canAccept','operations','state','trade','number','error','notice','result'));
    }

    private function jsonDisputeOrderLookup(Team $team, bool $canRecord)
    {
        if (!$canRecord) {
            return json(['code' => 0, 'info' => '当前平台角色无权录入争议', 'data' => ['orders' => []]]);
        }
        $shop = max(0, (int) $this->request->get('shop', 0));
        $query = trim((string) $this->request->get('q', ''));
        try {
            Team::check($shop > 0, '请选择商户');
            Team::check($query !== '', '请输入平台订单号');
            $cases = new Casebook($team);
            $rows = $cases->searchPayinOrders($shop, $query);
            if ($rows === [] && $cases->payinOrderExistsForOtherShop($shop, $query)) {
                return json(['code' => 0, 'error' => '该平台订单号不属于所选商户', 'data' => ['orders' => []]]);
            }
            $orders = array_map(static function (array $row): array {
                $currency = (string) $row['currency'];
                $available = (int) $row['dispute_available'];
                $wallet = (int) ($row['wallet_available'] ?? 0);
                return [
                    'id' => (int) $row['id'],
                    'trade_no' => (string) $row['trade_no'],
                    'merchant_reference' => (string) ($row['merchant_reference'] ?? ''),
                    'payment_reference' => (string) ($row['payment_reference'] ?? ''),
                    'currency' => $currency,
                    'amount_display' => Money::display((int) $row['amount'], $currency),
                    'captured_display' => Money::display((int) $row['captured'], $currency),
                    'available' => Money::toApiValue($available, $currency),
                    'available_display' => Money::display($available, $currency),
                    'wallet_available' => Money::toApiValue($wallet, $currency),
                    'wallet_available_display' => Money::display($wallet, $currency),
                ];
            }, $rows);
            return json(['code' => 1, 'data' => ['orders' => $orders]]);
        } catch (DomainException $exception) {
            return json(['code' => 0, 'info' => $exception->getMessage(), 'data' => ['orders' => []]]);
        }
    }
}
