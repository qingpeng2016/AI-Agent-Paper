<?php

declare(strict_types=1);

use app\fizzpay\service\Database;
use app\fizzpay\service\Finance;
use app\fizzpay\service\Identity;
use app\fizzpay\service\PaymentConfiguration;
use app\fizzpay\service\ReconciliationScreen;
use app\fizzpay\service\Statements;
use app\fizzpay\service\Team;
use think\Request;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$team = new Team(Database::connect());
$database = $team->db->query('SELECT DATABASE()')->fetchColumn();
if ($database !== ($argv[1] ?? null) || !preg_match('/_(test|synthetic)$/D', $database)) {
    throw new RuntimeException('请明确指定独立的合成测试库');
}

$key = bin2hex(random_bytes(6));
$finance = new Finance($team);
[$shop, $owner] = $team->tx(function () use ($team, $finance, $key): array {
    $owner = (new Identity($team))->register("funds-$key@example.test", bin2hex(random_bytes(15)));
    $shop = $team->createShop("Funds $key", "FUNDS-$key", $owner);
    $finance->post($shop, 'USD', ['available' => 1000, 'receivable' => 200], "OPEN-$key", '测试期初余额');

    return [$shop, $owner];
});

$account = ['currency' => 'USD', 'bank' => '合成银行', 'holder' => '合成账户', 'bank_code' => 'BANK-' . $key, 'account_number' => 'OLD-' . $key];
$original = $finance->banks()['USD'] ?? null;
try {
    $finance->updateBank($account, true, 0);
    $first = $finance->requestDeposit($shop, 'USD', 1000, bin2hex(random_bytes(16)), $owner, 1);
    $finance->updateBank(array_replace($account, ['account_number' => 'NEW-' . $key]), true, 0);
    $second = $finance->requestDeposit($shop, 'USD', 1000, bin2hex(random_bytes(16)), $owner, 1);
    $deposits = array_column($finance->deposits($shop), null, 'reference');
    $before = json_decode($deposits[$first]['instruction'], true, 512, JSON_THROW_ON_ERROR);
    $after = json_decode($deposits[$second]['instruction'], true, 512, JSON_THROW_ON_ERROR);
    Team::check($deposits[$first]['bank_id'] !== $deposits[$second]['bank_id'] && $before['account_number'] === 'OLD-' . $key && $after['account_number'] === 'NEW-' . $key, '平台换账户后须保留历史申请快照');
    $finance->updateBank($account, true, 0);
    Team::check($finance->banks()['USD']['id'] === $deposits[$first]['bank_id'], '同一个平台账户启用后沿用交易核对身份');
} finally {
    $finance->updateBank($original ?? ['currency' => 'USD'], $original !== null, 0);
}

$configuration = new PaymentConfiguration($team);
$candidate = $team->one("SELECT c.channel_id,c.method_id FROM fizzpay_channel_capability c JOIN fizzpay_payment_method m ON m.id=c.method_id WHERE c.currency='USD' AND m.kind='PAYIN' AND m.code='mock' LIMIT 1");
Team::check((bool) $candidate, '请先准备合成支付方式和渠道');
$method = (int) $candidate['method_id'];
$channel = (int) $candidate['channel_id'];
$scope = ['method_id' => $method, 'currency' => 'USD', 'fixed_currency' => 'USD'];
$configuration->saveShopFee($shop, 0, $scope + ['channel_id' => 0, 'fixed' => '0.10', 'bps' => 100]);
$configuration->saveShopFee($shop, 0, $scope + ['channel_id' => $channel, 'fixed' => '0.20', 'bps' => 200]);
$configuration->saveShopFee($shop, 0, $scope + ['channel_id' => $channel, 'fixed' => '0.90', 'bps' => 900, 'starts_at' => gmdate('Y-m-d\TH:i', time()+86400)]);
Team::check($configuration->quoteFee($shop, $method, 0, 'USD', 1000) === 20, '通用费率应按最小单位准确计算');
Team::check($configuration->quoteFee($shop, $method, $channel, 'USD', 1000) === 40, '渠道费率须优先于通用费率，待生效版本须忽略');

$statements = new Statements($team);
$bill = $statements->generate($shop, 'USD', 'CUSTOM', '2026-01-01', '2026-01-10');
$request = (new Request())->setMethod('GET')->withGet(['bill' => (string) $bill]);
$selected = ReconciliationScreen::load($team, $request, 'statement', $shop, 'test-csrf');
Team::check($selected['cycle'] === 'CUSTOM' && $selected['start'] === '2026-01-01' && $selected['end'] === '2026-01-10', '历史账单筛选须回填选中的周期');
$request = (new Request())->setMethod('POST')->withGet(['bill' => (string) $bill])->withPost(['csrf' => 'test-csrf', 'generate' => '1']);
$recreated = ReconciliationScreen::load($team, $request, 'statement', $shop, 'test-csrf');
Team::check((int) $recreated['statement']['version'] === 2 && $recreated['start'] === $selected['start'] && $recreated['end'] === $selected['end'], '历史账单重生成须在原周期创建新版本');
echo "已验证平台账户、历史申请快照、费率优先级及历史账单版本。\n";