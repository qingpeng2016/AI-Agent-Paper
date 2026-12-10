<?php

declare(strict_types=1);

namespace app\fizzpay\middleware;

use app\fizzpay\service\LoginPortal;
use Closure;
use think\App;
use think\Request;
use think\Response;

final class RbacLoginRoute
{
    public function __construct(private App $app) {}

    public function handle(Request $request, Closure $next): Response
    {
        $path = ltrim($request->pathinfo(), '/');
        if (str_starts_with($path, 'fizzpayadmin/login')) {
            LoginPortal::remember('ops');
        } elseif (str_starts_with($path, 'admin/login')) {
            LoginPortal::remember('admin');
        }
        $this->app->config->set(['app.rbac_login' => LoginPortal::loginRoute($request)]);
        return $next($request);
    }
}