<?php

declare(strict_types=1);
/**
 * +----------------------------------------------------------------------
 * | ThinkAdmin Plugin for ThinkAdmin
 * +----------------------------------------------------------------------
 * | 版权所有 2014~2026 ThinkAdmin [ thinkadmin.top ]
 * +----------------------------------------------------------------------
 * | 官方网站: https://thinkadmin.top
 * +----------------------------------------------------------------------
 * | 开源协议 ( https://mit-license.org )
 * | 免责声明 ( https://thinkadmin.top/disclaimer )
 * | 会员特权 ( https://thinkadmin.top/vip-introduce )
 * +----------------------------------------------------------------------
 * | gitee 代码仓库：https://gitee.com/zoujingli/ThinkAdmin
 * | github 代码仓库：https://github.com/zoujingli/ThinkAdmin
 * +----------------------------------------------------------------------
 */

namespace app\admin\controller;

use think\admin\Controller;
use think\admin\Exception;
use think\admin\extend\CodeExtend;
use think\admin\model\SystemUser;
use think\admin\service\AdminService;
use app\fizzpay\service\LoginPortal;
use think\admin\service\CaptchaService;

/**
 * 用户登录管理.
 * @class Login
 */
class Login extends Controller
{
    protected const OPERATIONS = false;

    /**
     * 后台登录入口.
     * @throws Exception
     */
    public function index()
    {
        if ($this->app->request->isGet()) {
            if (AdminService::isLogin() && static::OPERATIONS === ($this->app->session->get('user.usertype') === 'operator')) {
                $this->redirect(sysuri('admin/index/index'));
            } else {
                // 加载登录模板
                $this->title = static::OPERATIONS ? '运营后台登录' : '系统管理员登录';
                // 登录验证令牌
                $this->captchaType = 'LoginCaptcha';
                $this->captchaToken = CodeExtend::uuid();
                $captchaUrl = url(static::OPERATIONS ? 'fizzpayadmin/login/captcha' : 'admin/login/captcha', [], false)->build();
                // 更新后台主域名，用于部分无法获取域名的场景调用
                if ($this->request->domain() !== sysconf('base.site_host|raw')) {
                    sysconf('base.site_host', $this->request->domain());
                }
                $this->fetch('login/index', ['captchaUrl' => $captchaUrl]);
                return;
            }
        } else {
            $data = $this->_vali([
                'username.require' => '登录账号不能为空!',
                'username.min:4' => '账号不能少于4位字符!',
                'password.require' => '登录密码不能为空!',
                'password.min:4' => '密码不能少于4位字符!',
                'verify.require' => '图形验证码不能为空!',
                'uniqid.require' => '图形验证标识不能为空!',
            ]);
            if (!CaptchaService::instance()->check($data['verify'], $data['uniqid'])) {
                $this->error('图形验证码验证失败，请重新输入!');
            }
            /* ! 用户信息验证 */
            $map = ['username' => $data['username'], 'is_deleted' => 0];
            $user = SystemUser::mk()->where($map)->findOrEmpty();
            if ($user->isEmpty()) {
                $this->app->session->set('LoginInputSessionError', true);
                $this->error('登录账号或密码错误，请重新输入!');
            }
            if ($user['usertype'] === 'merchant') {
                $this->error('请从商户后台使用邮箱登录。', '/team.php?p=login');
            }
            if (empty($user['status'])) {
                $this->app->session->set('LoginInputSessionError', true);
                $this->error('账号已经被禁用，请联系管理员!');
            }
            if (md5("{$user['password']}{$data['uniqid']}") !== $data['password']) {
                $this->app->session->set('LoginInputSessionError', true);
                $this->error('登录账号或密码错误，请重新输入!');
            }
            $operator = $user['usertype'] === 'operator';
            if (static::OPERATIONS !== $operator || (static::OPERATIONS && $user['username'] === AdminService::getSuperName())) {
                $this->error(
                    $operator ? '请从运营后台登录。' : '请从系统管理员入口登录。',
                    sysuri($operator ? 'fizzpayadmin/login/index' : 'admin/login/index')
                );
            }
            $this->verifyAdditionalFactor((int) $user['id']);
            if ($operator || $this->app->session->get('user.usertype') === 'operator') {
                $session = $this->app->session;
                $session->clear();
                $session->regenerate(true);
                $this->app->cookie->set($session->getName(), $session->getId());
            }
            $user->hidden(['sort', 'status', 'password', 'is_deleted']);
            $this->app->session->set('user', $user->toArray());
            $this->app->session->delete('LoginInputSessionError');
            // 更新登录次数
            $user->where(['id' => $user->getAttr('id')])->inc('login_num')->update([
                'login_at' => date('Y-m-d H:i:s'), 'login_ip' => $this->app->request->ip(),
            ]);
            // 刷新用户权限
            AdminService::apply(true);
            LoginPortal::remember($operator ? 'ops' : 'admin');
            sysoplog('系统用户登录', '登录系统后台成功');
            $this->success('登录成功', sysuri('admin/index/index'));
        }
    }

    protected function verifyAdditionalFactor(int $user): void {}

    /**
     * 生成验证码
     */
    public function captcha()
    {
        $input = $this->_vali([
            'type.require' => '类型不能为空!',
            'token.require' => '标识不能为空!',
        ]);
        $image = CaptchaService::instance()->initialize();
        $captcha = ['image' => $image->getData(), 'uniqid' => $image->getUniqid()];
        // 未发生异常时，直接返回验证码内容
        if (!$this->app->session->get('LoginInputSessionError')) {
            $captcha['code'] = $image->getCode();
        }
        $this->success('生成验证码成功', $captcha);
    }

    /**
     * 退出登录.
     */
    public function out()
    {
        $operator = $this->app->session->get('user.usertype') === 'operator';
        $this->app->session->destroy();
        $this->success('退出登录成功!', sysuri($operator ? 'fizzpayadmin/login/index' : 'admin/login/index'));
    }
}
