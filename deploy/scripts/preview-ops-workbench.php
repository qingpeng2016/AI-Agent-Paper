<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2) . '/front/web-pc/';
chdir($root . 'public');

$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_HOST'] = '216.236.43.172';
$_SERVER['REQUEST_URI'] = '/fizzpayadmin/index/index.html?panel=1';
$_GET = ['s' => '/fizzpayadmin/index/index.html', 'panel' => '1'];

session_start();
$_SESSION['user'] = [
    'id' => 1,
    'usertype' => '',
    'username' => 'admin',
    'nickname' => '预览',
    'status' => 1,
    'authorize' => '1',
    'nodes' => ['fizzpayadmin/index/index'],
];

ob_start();
require 'index.php';
$html = ob_get_clean();

$out = dirname(__DIR__, 2) . '/front/web-pc/public/_preview-workbench.html';
file_put_contents($out, $html);
echo 'bytes=' . strlen($html) . ' path=' . $out . PHP_EOL;
if (strlen($html) < 500) {
    echo $html . PHP_EOL;
    exit(1);
}
exit(0);