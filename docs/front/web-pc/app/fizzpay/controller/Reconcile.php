<?php

declare(strict_types=1);

namespace app\fizzpay\controller;

class Reconcile extends MerchantPage
{
    /**
     * @deprecated 资金对账页面已下线
     * @auth true
     */
    public function index()
    {
        $scope = $this->request->get('merchant') === '1' ? ['merchant' => '1'] : [];
        $this->redirect('/fizzpay/trade/index.html?' . http_build_query(['page' => 'payin', 'panel' => '1'] + $scope));
    }
}