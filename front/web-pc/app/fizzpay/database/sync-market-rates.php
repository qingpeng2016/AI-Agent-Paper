<?php

declare(strict_types=1);

use app\fizzpay\service\Database;
use app\fizzpay\service\MarketRateFeed;
use app\fizzpay\service\Team;
use think\App;
use think\admin\service\RuntimeService;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__, 3) . '/vendor/autoload.php';
$app = RuntimeService::init(new App(dirname(__DIR__, 3) . '/'));
$app->initialize();

$database = $argv[1] ?? null;
if (!is_string($database) || $database === '') {
    fwrite(STDERR, "用法: php sync-market-rates.php <数据库名>\n");
    exit(1);
}

$connected = (string) Database::connect()->query('SELECT DATABASE()')->fetchColumn();
if ($connected !== $database) {
    fwrite(STDERR, "当前连接库为 {$connected}，与参数 {$database} 不一致\n");
    exit(1);
}

$team = new Team(Database::connect());
$result = (new MarketRateFeed($team))->sync();
$line = date('c') . ' ok=' . ($result['ok'] ? '1' : '0') . ' pairs=' . $result['pairs'] . ' msg=' . $result['message'] . PHP_EOL;
fwrite(STDOUT, $line);

exit($result['ok'] ? 0 : 1);