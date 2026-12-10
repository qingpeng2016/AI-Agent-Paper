<?php

declare(strict_types=1);

namespace app\fizzpayadmin\controller;

class Reconcile extends Page
{
    public const GENERATE = 'fizzpayadmin/reconcile/generate';

    /**
     * @deprecated 功能已下线
     * @auth true
     */
    public function generate()
    {
        $this->redirect(sysuri('fizzpayadmin/index/index'));
    }

    /**
     * @deprecated 功能已下线
     * @auth true
     */
    public function statement()
    {
        $this->redirect(sysuri('fizzpayadmin/index/index'));
    }

    /**
     * @deprecated 功能已下线
     * @auth true
     */
    public function trace()
    {
        $this->redirect(sysuri('fizzpayadmin/index/index'));
    }
}