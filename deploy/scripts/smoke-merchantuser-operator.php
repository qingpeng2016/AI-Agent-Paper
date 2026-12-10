<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2) . '/front/web-pc/';
chdir($root . 'public');

$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_HOST'] = '127.0.0.1';
$_SERVER['REQUEST_URI'] = '/fizzpay/merchant_user/index.html?shop=1&panel=1';
$_GET = ['s' => '/fizzpay/merchant_user/index.html', 'shop' => '1', 'panel' => '1'];

session_start();
$_SESSION['user'] = [
    'id' => 10019,
    'usertype' => 'operator',
    'username' => 'ops-demo',
    'nickname' => '运营测试',
    'status' => 1,
    'authorize' => '2',
];

ob_start();
require 'index.php';
$body = ob_get_clean();

$opsForbidden = str_contains($body, '运营账号无权访问此入口');
$pageOk = str_contains($body, 'merchant_users/batch') || str_contains($body, '暂无用户档案');
echo 'ops_forbidden=' . ($opsForbidden ? 'yes' : 'no') . ' page_ok=' . ($pageOk ? 'yes' : 'no') . PHP_EOL;
if (!$pageOk || $opsForbidden) {
    echo substr($body, 0, 600) . PHP_EOL;
}
exit(!$opsForbidden && $pageOk ? 0 : 1);