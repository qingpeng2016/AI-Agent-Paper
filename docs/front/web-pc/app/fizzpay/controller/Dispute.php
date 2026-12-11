<?php

declare(strict_types=1);

namespace app\fizzpay\controller;

use app\fizzpay\service\Casebook;
use app\fizzpay\service\Database;
use app\fizzpay\service\Team;
use DomainException;
use think\exception\HttpResponseException;

class Dispute extends MerchantPage
{
    /**
     * 商户争议
     * @menu true
     */
    public function index()
    {
        $team = new Team(Database::connect());
        $access = $this->merchantScope($team);
        $ctx = $access['context'];
        if (!array_intersect(['dispute','accept_dispute'],$ctx['rights'])) abort(403,'无权查看争议');
        $shop = (int) $ctx['shop_id'];
        $shopName = $ctx['shop'];
        $title = '争议';
        $scope = $access['platform'] ? ['shop'=>$shop] : ['merchant'=>'1'];
        $url = static fn (array $data=[]): string => '/fizzpay/dispute/index.html?' . http_build_query($data + ['panel'=>'1'] + $scope);
        if ($this->request->get('panel') !== '1') return $this->frame($title,$url());
        $canAccept = !$access['platform'] && in_array('accept_dispute',$ctx['rights'],true);
        $state = (string) $this->request->get('state','');
        $trade = (string) $this->request->get('trade','');
        $number = max(1,min(10000,(int) $this->request->get('number',1)));
        $csrf = $access['csrf'];
        $cases = new Casebook($team);
        $error = $this->pullMerchantFlashError();
        $notice = $this->request->get('saved') === '1' ? '争议已完成，已按扣除金额结算，剩余冻结已退回可用余额。' : '';
        if ($this->request->isPost()) {
            if (!$canAccept) abort(403);
            try {
                $data = $this->request->post();
                Team::check(is_string($data['csrf'] ?? null) && hash_equals($csrf,$data['csrf']), '页面已过期');
                Team::check(($data['op'] ?? '') === 'accept', '未知争议操作');
                $cases->accept($shop,(int) ($data['id'] ?? 0),$access['user']);
                $this->redirect($url(['saved'=>1]),303);
            } catch (HttpResponseException $exception) {
                throw $exception;
            } catch (DomainException $exception) {
                $this->stashMerchantFlashError($exception->getMessage());
                $this->redirect($url(), 303);
            } catch (\Throwable $exception) {
                $detail = trim($exception->getMessage());
                $this->stashMerchantFlashError($detail !== '' ? $detail : '接受争议失败，请稍后重试。');
                $this->redirect($url(), 303);
            }
        }
        $result = $cases->listing('dispute',$shop,$state,$trade,$number);
        $operations = $canRecord = false;
        $shopChoices = $access['choices'];
        $page = 'dispute';
        $escape = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8');
        ob_start();
        require dirname(__DIR__) . '/view/layout/start.php';
        require dirname(__DIR__) . '/view/cases/index.php';
        require dirname(__DIR__) . '/view/layout/end.php';
        return response(ob_get_clean())->header(['Cache-Control'=>'no-store','X-Frame-Options'=>'SAMEORIGIN']);
    }
}
