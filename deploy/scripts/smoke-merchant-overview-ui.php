<?php

declare(strict_types=1);

/**
 * 验商户概览页是否为「前端 Tab」实现（无整页 currency 链接）。
 * 在 APP 机执行: php deploy/scripts/smoke-merchant-overview-ui.php [shop_id]
 */
use app\fizzpay\service\Database;
use app\fizzpay\service\Finance;
use app\fizzpay\service\Money;
use app\fizzpay\service\Team;
use app\fizzpay\service\Treasury;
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
$currencies = Money::accountOverviewCurrencies(array_keys($balances));
if (count($currencies) < 2) {
    echo "skip=need_at_least_two_balance_currencies count=" . count($currencies) . PHP_EOL;
    exit(0);
}

$convertCurrency = 'CNY';
$convertedByTarget = [];
foreach (array_keys(Money::SYMBOLS) as $targetCode) {
    try {
        $convertedByTarget[$targetCode] = $finance->balancesInCurrency($balances, $targetCode, $treasury);
    } catch (Throwable) {
        $convertedByTarget[$targetCode] = [
            'components' => array_fill_keys(array_keys(Finance::COMPONENTS), 0),
            'partial' => true,
        ];
    }
}

$currency = $currencies[0];
$page = 'overview';
$title = '概览';
$platform = false;
$previewShops = [];
$shopName = (string) ($team->one('SELECT name FROM team_shop WHERE id=?', [$shop])['name'] ?? $shop);
$error = '';
$notice = '';
$recent = [];
$analysis = [];
$csrf = '';
$start = $end = $component = '';
$url = static fn (array $parameters = []): string => '/fizzpay/account/index.html?' . http_build_query(
    $parameters + ['page' => 'overview', 'panel' => 1, 'merchant' => 1, 'convert_currency' => $convertCurrency]
);

ob_start();
require $root . '/app/fizzpay/view/account/index.php';
$html = ob_get_clean();

$fail = [];
if (!str_contains($html, 'data-overview-shell')) {
    $fail[] = 'missing data-overview-shell';
}
if (!str_contains($html, 'data-overview-balance-tab')) {
    $fail[] = 'missing balance tab buttons';
}
if (!str_contains($html, 'fizzpayOverviewPickBalance')) {
    $fail[] = 'missing pickBalance handler';
}
if (preg_match('/overview-currency-tabs[\s\S]*?<a\s+href="\/fizzpay\/account/', $html) === 1) {
    $fail[] = 'still has currency anchor full-page links';
}
$panelCount = substr_count($html, 'data-overview-balance-panel');
if ($panelCount < 2) {
    $fail[] = "expected>=2 balance panels got={$panelCount}";
}

if ($fail !== []) {
    fwrite(STDERR, 'FAIL: ' . implode('; ', $fail) . PHP_EOL);
    exit(2);
}

echo 'ok=1 shop=' . $shop . ' tabs=' . count($currencies) . ' panels=' . $panelCount . PHP_EOL;
exit(0);