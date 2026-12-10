<?php

declare(strict_types=1);

namespace app\fizzpay\controller;

use app\fizzpay\service\CheckoutFlow;
use app\fizzpay\service\Database;
use app\fizzpay\service\Team;
use DomainException;
use think\admin\Controller;

class Checkout extends Controller
{
    public function index()
    {
        $token = $this->request->get('token','');
        if (!is_string($token) || preg_match('/^[a-f0-9]{48}$/D',$token)!==1) abort(404,'未找到支付会话');
        $flow = new CheckoutFlow(new Team(Database::connect()));
        $session = $flow->get($token);
        if (!$session) abort(404,'未找到支付会话');
        $url = '/fizzpay/checkout/index.html?token=' . $token;
        $error = '';
        if ($this->request->isPost()) {
            try {
                $data = $this->request->post();
                $flow->advance($token,(string) ($data['csrf'] ?? ''),(string) ($data['action'] ?? ''),($data['challenge'] ?? '') === '1');
                $this->redirect($url,303);
            } catch (DomainException $exception) { $error=$exception->getMessage(); }
        }
        $state = $session['state'];
        if (in_array($state,['OPEN','CHALLENGE'],true) && $session['expires_at'] <= gmdate('Y-m-d H:i:s')) $state='EXPIRED';
        $escape = static fn (mixed $v): string => htmlspecialchars((string) $v,ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8');
        ob_start();
        require dirname(__DIR__) . '/view/checkout/index.php';
        return response(ob_get_clean())->header(['Cache-Control'=>'no-store','X-Frame-Options'=>'DENY','Referrer-Policy'=>'no-referrer']);
    }

    public function result()
    {
        $outcome = $this->request->get('outcome') === 'cancelled' ? '已取消支付' : '已返回商户页面';
        return view('checkout/result',compact('outcome'))->header(['Cache-Control'=>'no-store']);
    }
}
