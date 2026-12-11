<?php

declare(strict_types=1);

namespace app\fizzpayadmin\controller;

use app\fizzpay\service\Database;
use app\fizzpay\service\Finance;
use app\fizzpay\service\Identity;
use app\fizzpay\service\PaymentConfiguration;
use app\fizzpay\service\Team;
use app\fizzpayadmin\model\MerchantDirectory;
use DomainException;

class Merchant extends Page
{
    public const NODE = 'fizzpayadmin/merchant/index';
    public const RECOVERY = 'fizzpayadmin/merchant/recovery';
    public const FEES = 'fizzpayadmin/merchant/fees';

    /**
     * 配置商户专属费率
     * @auth true
     */
    public function fees()
    {
        $this->requireNode(self::FEES);
        $this->redirect(sysuri(self::NODE));
    }

    /**
     * 恢复商户登录身份
     * @auth true
     */
    public function recovery()
    {
        $this->requireNode(self::RECOVERY);
        $this->redirect(sysuri(self::NODE));
    }

    /**
     * 商户管理
     * @auth true
     * @menu true
     */
    public function index()
    {
        $actor = $this->requireNode(self::NODE);
        $shopId = (int) $this->request->get('shop', 0);
        $query = $this->request->get('q', '');
        $search = is_string($query) ? trim($query) : '';
        $title = $shopId > 0 ? '商户详情' : '商户管理';
        if ($this->request->get('panel') !== '1') {
            return $this->panel($title, self::NODE, ['shop' => $shopId, 'q' => $search]);
        }
        $team = new Team(Database::connect());
        $finance = new Finance($team);
        $directory = new MerchantDirectory($team);
        $csrf = $this->csrf();
        $error = $inviteUrl = $notice = '';
        $canRecover = $this->hasNode(self::RECOVERY);
        $canManageFees = $this->hasNode(self::FEES);
        $configuration = new PaymentConfiguration($team);
        if ($this->request->isPost()) {
            try {
                $data = $this->request->post();
                Team::check(is_string($data['csrf'] ?? null) && hash_equals($csrf,$data['csrf']), '页面已过期');
                $action = $data['op'] ?? '';
                if ($action === 'create' && !$shopId) {
                    $invitation = $directory->create($actor,$data);
                    $shopId = $invitation['shop'];
                } elseif ($action === 'resend' && $shopId) {
                    $invitation = $directory->resend($actor,$shopId,(string) ($data['email'] ?? ''));
                } elseif ($action === 'profile' && $shopId) {
                    $directory->saveProfile($actor,$shopId,$data);
                } elseif ($action === 'brand' && $shopId) {
                    $directory->saveBrand($actor,$shopId,$data,$_FILES['logo'] ?? []);
                } elseif ($action === 'fee' && $shopId) {
                    if (!$canManageFees) abort(403, '当前账号无权设置商户费率');
                    $configuration->saveShopFee($shopId,$actor,$data);
                } elseif ($shopId && $action === 'recover_password') {
                    if (!$canRecover) abort(403, '当前账号无权恢复登录身份');
                    $directory->recover($shopId,$actor,(int) ($data['user_id'] ?? 0),$action);
                } else { abort(400,'未知商户操作'); }
                $notice = $action === 'recover_password' ? '恢复邮件已发送到成员邮箱。' : '操作已保存。';
                if (isset($invitation)) {
                    $sent = Identity::deliver($invitation['email'],'accept',$invitation['token']);
                    $team->rows('UPDATE team_invite SET delivery=? WHERE token_hash=?',[$sent?'SENT':'FAILED',hash('sha256',$invitation['token'])]);
                    $inviteUrl = '/team.php?p=accept&token=' . $invitation['token'];
                    $notice = $sent ? 'Owner 邀请已发送。' : 'Owner 邀请已创建，可复制邀请链接。';
                    $title = '商户详情';
                }
            } catch (DomainException $exception) { $error = $exception->getMessage(); }
        }
        $shop = $shopId > 0 ? $team->one('SELECT * FROM team_shop WHERE id=?', [$shopId]) : null;
        if ($shopId > 0 && !$shop) {
            abort(404, '未找到该商户');
        }
        $page = max(1, min((int) $this->request->get('number', 1), 10000));
        $size = (int) $this->request->get('size', 20);
        $size = in_array($size, [10, 20, 50], true) ? $size : 20;
        $offset = ($page - 1) * $size;
        $match = '%' . addcslashes($search, '%_\\') . '%';
        $shops = $shop ? [] : $team->rows("SELECT id,code,name FROM team_shop WHERE name LIKE ? OR code LIKE ? ORDER BY id DESC LIMIT $size OFFSET $offset", [$match, $match]);
        $total = $shop ? 0 : (int) $team->one('SELECT COUNT(*) AS total FROM team_shop WHERE name LIKE ? OR code LIKE ?', [$match, $match])['total'];
        $balances = $shop ? $finance->balances($shopId) : [];
        $profile = $shop ? $directory->profile($shopId) : [];
        $brand = $shop ? $directory->brand($shopId) : [];
        $members = $shop ? $directory->members($shopId) : [];
        $fees = $shop ? $directory->fees($shopId) : [];
        $methods = $shop && $canManageFees ? $configuration->methods() : [];
        $channels = $shop && $canManageFees ? $configuration->channels() : [];
        $url = static fn (array $data = []): string => '/fizzpayadmin/merchant/index.html?' . http_build_query($data + ['panel' => 1]);
        return $this->render('merchant/index', compact('title', 'shop', 'shops', 'search', 'size', 'page', 'total', 'balances', 'url','csrf','error','notice','inviteUrl','canRecover','canManageFees','profile','brand','members','fees','methods','channels'));
    }
}
