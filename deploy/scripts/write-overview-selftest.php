<?php

declare(strict_types=1);

/**
 * 生成商户概览 Tab 自测页（仅测试机 deploy 写入 public/static/）。
 */
use app\fizzpay\service\Database;
use app\fizzpay\service\Finance;
use app\fizzpay\service\Money;
use app\fizzpay\service\Team;
use app\fizzpay\service\Treasury;
use think\App;
use think\admin\service\RuntimeService;

$root = dirname(__DIR__, 2) . '/front/web-pc';
$out = $root . '/public/static/overview-tab-selftest.html';
require $root . '/vendor/autoload.php';
$app = RuntimeService::init(new App($root . '/'));
$app->initialize();

$team = new Team(Database::connect());
$row = $team->one('SELECT id FROM team_shop ORDER BY id DESC LIMIT 1');
$shop = $row ? (int) $row['id'] : 0;
if ($shop <= 0) {
    fwrite(STDERR, "no shop\n");
    exit(1);
}

$finance = new Finance($team);
$treasury = new Treasury($team);
$balances = $finance->balances($shop);
$currencies = Money::accountOverviewCurrencies(array_keys($balances));
if (count($currencies) < 2) {
    fwrite(STDERR, "need >=2 currencies\n");
    exit(1);
}

$convertCurrency = 'CNY';
$convertedByTarget = [];
foreach (array_keys(Money::SYMBOLS) as $targetCode) {
    $convertedByTarget[$targetCode] = $finance->balancesInCurrency($balances, $targetCode, $treasury);
}

$currency = $currencies[0];
$page = 'overview';
$title = '概览';
$platform = false;
$previewShops = [];
$shopName = (string) ($team->one('SELECT name FROM team_shop WHERE id=?', [$shop])['name'] ?? $shop);
$error = $notice = $csrf = '';
$recent = $analysis = [];
$start = $end = $component = '';
$url = static fn (array $parameters = []): string => '#';

ob_start();
require $root . '/app/fizzpay/view/account/index.php';
$fragment = ob_get_clean();

$second = $currencies[1];
$jsFirst = json_encode($currencies[0], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
$jsSecond = json_encode($second, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
$html = <<<HTML
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>概览 Tab 自测</title>
<link rel="stylesheet" href="/static/team.css?v=workspace-ui-56">
<script src="/static/plugs/jquery/jquery.min.js"></script>
<script src="/static/admin.js"></script>
<script src="/static/extra/script.js"></script>
<style>
body.fizzpay-merchant-console { margin: 0; padding: 24px; background: #f4f7f6; }
#selftest-banner { font: 600 15px/1.4 system-ui,sans-serif; padding: 12px 16px; border-radius: 8px; margin-bottom: 16px; }
#selftest-banner.pass { background: #d1fae5; color: #065f46; border: 1px solid #6ee7b7; }
#selftest-banner.fail { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
#selftest-banner.pending { background: #e0f2fe; color: #0c4a6e; border: 1px solid #7dd3fc; }
</style>
</head>
<body class="fizzpay-merchant-console platform-team">
<div id="selftest-banner" class="pending" role="status">运行中…</div>
{$fragment}
<script>
(function () {
  function fail(msg) {
    var b = document.getElementById('selftest-banner');
    b.className = 'fail';
    b.textContent = 'FAIL: ' + msg;
  }
  function pass(msg) {
    var b = document.getElementById('selftest-banner');
    b.className = 'pass';
    b.textContent = 'PASS: ' + msg;
  }
  function tryTest() {
  try {
    var shell = document.querySelector('[data-overview-shell]');
    if (!shell) return fail('missing overview shell');
    if (typeof window.fizzpayOverviewPickBalance !== 'function') return fail('missing fizzpayOverviewPickBalance');
    var href0 = location.href;
    var first = __JS_FIRST__;
    var second = __JS_SECOND__;
    var firstPanel = shell.querySelector('[data-overview-balance-panel="' + first + '"]');
    var secondPanel = shell.querySelector('[data-overview-balance-panel="' + second + '"]');
    if (!firstPanel || !secondPanel) return fail('missing panels');
    window.fizzpayOverviewPickBalance(shell, second);
    if (location.href !== href0) return fail('navigation occurred');
    if (!secondPanel.hidden) { /* ok */ } else return fail('second panel not visible');
    if (!firstPanel.hidden) return fail('first panel still visible');
    window.fizzpayOverviewPickBalance(shell, first);
    if (!firstPanel.hidden && secondPanel.hidden) {
      pass('Tab 切换无刷新 · shop {$shop} · ' + first + ' ↔ ' + second);
    } else {
      fail('toggle back failed');
    }
  } catch (e) {
    fail(e && e.message ? e.message : String(e));
  }
  }
  function run() {
    if (typeof window.fizzpayOverviewPickBalance !== 'function') {
      return setTimeout(run, 50);
    }
    tryTest();
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', run);
  } else {
    run();
  }
})();
</script>
</body>
</html>
HTML;

$html = str_replace(['__JS_FIRST__', '__JS_SECOND__'], [$jsFirst, $jsSecond], $html);
$html = str_replace('{$fragment}', $fragment, $html);
$html = str_replace('{$shop}', (string) $shop, $html);

file_put_contents($out, $html);
echo "wrote={$out} shop={$shop} currencies=" . implode(',', $currencies) . PHP_EOL;