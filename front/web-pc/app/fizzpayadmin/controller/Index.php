<?php

declare(strict_types=1);

namespace app\fizzpayadmin\controller;

use app\fizzpayadmin\model\Workbench;
use app\fizzpay\service\Database;
use app\fizzpay\service\PlatformProfit;
use app\fizzpay\service\Team;
use think\admin\service\AdminService;

class Index extends Page
{
    /**
     * 运营工作台
     * @auth true
     * @menu true
     */
    public function index()
    {
        $node = 'fizzpayadmin/index/index';
        $title = '工作台';
        $this->requireNode($node);
        if ($this->request->get('panel') !== '1') {
            return $this->panel($title, $node);
        }
        $team = new Team(Database::connect());
        $alerts = (new Workbench($team))->summary();
        $platformProfit = (new PlatformProfit($team))->dashboard();
        $links = [];
        $entries = [
            Merchant::NODE => ['商户管理', '查看商户资料与账户余额'],
            'fizzpayadmin/treasury/withdraw' => ['提现管理', '提现记录与提现账号'],
            'fizzpayadmin/trade/payin' => ['收款交易', '查询商户收款及渠道尝试'],
            'fizzpayadmin/trade/payout' => ['付款交易', '查询商户付款及处理记录'],
            'fizzpayadmin/trade/refunds' => ['退款记录', '跨商户查询收款退款及上游参考号'],
            'fizzpayadmin/cases/dispute' => ['争议', '查询交易争议与裁决'],
        ];
        foreach ($entries as $route => [$name, $description]) {
            if (AdminService::check($route)) {
                $links[] = ['name' => $name, 'description' => $description, 'url' => admuri($route)];
            }
        }
        return $this->render('index/index', compact('title', 'alerts', 'links', 'platformProfit'));
    }
}
