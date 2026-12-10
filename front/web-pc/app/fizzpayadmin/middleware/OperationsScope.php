<?php

declare(strict_types=1);

namespace app\fizzpayadmin\middleware;

use Closure;
use think\admin\service\NodeService;
use think\App;
use think\Request;
use think\Response;

final class OperationsScope
{
    /** 运营账号可使用的系统外壳（登录、主题等） */
    private const ADMIN_SHELL_NODES = [
        'admin/index/index',
        'admin/index/info',
        'admin/index/pass',
        'admin/index/theme',
        'admin/login/index',
        'admin/login/captcha',
        'admin/login/out',
        'admin/api.plugs/script',
    ];

    public function __construct(private App $app) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->app->session->get('user.usertype') !== 'operator') {
            return $next($request);
        }
        $node = NodeService::getCurrent();
        if (str_starts_with($node, 'fizzpayadmin/')) {
            return $next($request);
        }
        // 商户后台（含控制台内嵌）：运营只读巡检，新增菜单不必再改此处
        if (str_starts_with($node, 'fizzpay/')) {
            if (str_starts_with($node, 'fizzpay/api/') || str_starts_with($node, 'fizzpay/team/')) {
                abort(403, '运营账号无权访问此入口。');
            }

            return $next($request);
        }
        if (in_array($node, self::ADMIN_SHELL_NODES, true)) {
            return $next($request);
        }
        abort(403, '运营账号无权访问此入口。');
    }
}