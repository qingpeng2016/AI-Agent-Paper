<?php

declare(strict_types=1);

namespace app\fizzpayadmin\controller;

class Funds extends Page
{
    public const NODE = 'fizzpayadmin/funds/index';
    public const BANKS = 'fizzpayadmin/funds/banks';

    /**
     * @deprecated 功能已下线
     * @auth true
     */
    public function banks()
    {
        $this->redirect(sysuri('fizzpayadmin/index/index', ['panel' => '1']), 303);
    }

    /**
     * @deprecated 功能已下线
     * @auth true
     */
    public function index()
    {
        $this->redirect(sysuri('fizzpayadmin/index/index', ['panel' => '1']), 303);
    }
}