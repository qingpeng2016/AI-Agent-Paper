<?php
declare(strict_types=1);

namespace app\fizzpay\controller;

use app\fizzpay\service\Database;
use app\fizzpay\service\LoginPortal;
use app\fizzpay\service\Identity;
use app\fizzpay\service\Team as MerchantTeam;
use DomainException;
use think\admin\Controller;
use think\admin\service\AdminService;

class Team extends Controller
{
    /**
     * 商户团队管理
     * @auth true
     * @menu true
     */
    public function index()
    {
        if (!AdminService::isLogin()) {
            $this->redirect(LoginPortal::loginUrl($this->request));
        }

        $titles = ['members' => '团队成员', 'roles' => '角色权限', 'profile' => '个人资料'];
        $requested = $this->request->get('page', 'members');
        $page = is_string($requested) && isset($titles[$requested]) ? $requested : 'members';
        $team = new MerchantTeam(Database::connect());
        $uid = AdminService::getUserId();
        $user = $team->one("SELECT username,nickname,contact_mail FROM system_user WHERE id=? AND status=1 AND is_deleted=0 AND COALESCE(usertype,'')<>'merchant'", [$uid]);
        if (!$user) {
            $this->error('系统账号已停用或登录已失效。', LoginPortal::loginUrl($this->request), 0);
        }

        $canManage = $user['username'] === AdminService::getSuperName();
        $nodes = $this->app->session->get('user.nodes', []);
        if (!$canManage && !in_array('fizzpay/team/index', $nodes, true)) {
            $this->error('当前系统账号无权访问商户团队。');
        }
        if ($this->request->get('panel') !== '1') {
            $this->fetch('team/index', [
                'title' => $titles[$page],
                'panelUrl' => sysuri('fizzpay/team/index', ['page' => $page, 'panel' => '1']),
            ]);
            return;
        }

        $session = $this->app->session;
        $csrf = $session->get('team.panel.csrf');
        if (!is_string($csrf)) {
            $csrf = bin2hex(random_bytes(32));
            $session->set('team.panel.csrf', $csrf);
        }
        $shops = $team->rows('SELECT id, code, name FROM team_shop ORDER BY id');
        $shopById = array_column($shops, null, 'id');
        $requestedShop = (int) $this->request->get('shop', $session->get('team.panel.shop', 0));
        $sid = isset($shopById[$requestedShop]) ? $requestedShop : (int) ($shops[0]['id'] ?? 0);
        $notice = (string) $session->get('team.panel.notice', '');
        $session->delete('team.panel.notice');
        $error = '';
        if ($this->request->isPost()) {
            try {
                $data = $this->request->post();
                MerchantTeam::check(is_string($data['csrf'] ?? null) && hash_equals($csrf, $data['csrf']), '页面已过期，请刷新');
                $op = $data['op'] ?? '';
                if ($op === 'switch') {
                    $target = (int) ($data['target'] ?? 0);
                    MerchantTeam::check(isset($shopById[$target]), '请选择有效商户');
                    $sid = $target;
                    $session->set('team.panel.shop', $sid);
                } else {
                    MerchantTeam::check($canManage, '当前账号仅可查看商户团队');
                    MerchantTeam::check($sid > 0 && (int) ($data['shop'] ?? 0) === $sid, '当前商户已变化，请刷新页面');
                    $invite = $team->changeForPlatform($uid, $sid, $op, $data);
                    $session->set('team.panel.notice', $op === 'invite' ? (new Identity($team))->sendInvitation($invite) : '已保存');
                }
                $this->redirect(sysuri('fizzpay/team/index', ['page' => $page, 'panel' => '1', 'shop' => $sid]), 303);
            } catch (DomainException $exception) {
                $error = $exception->getMessage();
            }
        }

        $platform = true;
        $ctx = $sid && isset($shopById[$sid]) ? [
            'rights' => $canManage ? array_keys(MerchantTeam::RIGHTS) : ['members', 'roles'],
            'is_owner' => false,
            'shop' => $shopById[$sid]['name'],
            'shop_code' => $shopById[$sid]['code'],
        ] : [];
        ob_start();
        require dirname(__DIR__) . '/view/team/portal.php';
        return response(ob_get_clean())->header(['Cache-Control' => 'no-store', 'X-Frame-Options' => 'SAMEORIGIN']);
    }
}
