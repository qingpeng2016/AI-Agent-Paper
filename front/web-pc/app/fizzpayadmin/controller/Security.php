<?php

declare(strict_types=1);

namespace app\fizzpayadmin\controller;

class Security extends Page
{
    public const NODE = 'fizzpayadmin/security/index';

    /**
     * 运营账号安全
     * @auth true
     * @menu true
     */
    public function index()
    {
        $this->requireNode(self::NODE);
        $title='运营安全设置';
        if ($this->request->get('panel')!=='1') return $this->panel($title,self::NODE);
        $csrf=$this->csrf();
        $isOperator=$this->app->session->get('user.usertype')==='operator';
        $error=$notice='';
        return $this->render('security/index',compact('title','csrf','isOperator','error','notice'));
    }
}
