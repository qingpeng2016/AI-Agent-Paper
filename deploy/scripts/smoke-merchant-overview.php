<?php

declare(strict_types=1);

/**
 * 服务器上验算概览余额换算（需 APP 数据库环境，由 deploy 注入 DB_*）。
 * 用法: php deploy/scripts/smoke-merchant-overview.php [shop_id]
 */
use app\fizzpay\service\Database;
use app\fizzpay\service\Finance;
use app\fizzpay\service\Treasury;
use app\fizzpay\service\Team;
use think\App;
use think\admin\service\RuntimeService;

$root = dirname(__DIR__, 2) . '/front/web-pc';
require $root . '/vendor/autoload.php';
$app = RuntimeService::init(new App($root . '/'));
$app->initialize();

$team = new Team(Database::connect());
$shopArg = $argv[1] ?? null;
$shop = is_string($shopArg) && $shopArg !== '' ? (int) $shopArg : 0;
if ($shop <= 0) {
    $row = $team->one('SELECT id FROM team_shop ORDER BY id DESC LIMIT 1');
    $shop = $row ? (int) $row['id'] : 0;
}
if ($shop <= 0) {
    fwrite(STDERR, "no shop\n");
    exit(1);
}

$finance = new Finance($team);
$treasury = new Treasury($team);
$balances = $finance->balances($shop);
$conv = $finance->balancesInCurrency($balances, 'CNY', $treasury);
$avail = (int) ($conv['components']['available'] ?? 0);
echo "shop={$shop} currencies=" . implode(',', array_keys($balances)) . " cny_available_minor={$avail} partial=" . ($conv['partial'] ? '1' : '0') . PHP_EOL;
exit($avail > 0 || array_keys($balances) === [] ? 0 : 2);