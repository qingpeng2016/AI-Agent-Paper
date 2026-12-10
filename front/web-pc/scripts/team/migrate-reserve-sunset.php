<?php

declare(strict_types=1);

use app\fizzpay\service\Database;
use app\fizzpay\service\Finance;
use app\fizzpay\service\Team;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$dbName = $argv[1] ?? '';
if ($dbName === '' || !preg_match('/^[a-zA-Z0-9_]+$/', $dbName)) {
    fwrite(STDERR, "用法: php scripts/team/migrate-reserve-sunset.php <database>\n");
    exit(1);
}

$team = new Team(Database::connect());
$live = (string) $team->db->query('SELECT DATABASE()')->fetchColumn();
if ($live !== $dbName) {
    fwrite(STDERR, "当前连接库为 {$live}，与参数 {$dbName} 不一致\n");
    exit(1);
}

$finance = new Finance($team);
$merged = $team->tx(function () use ($team, $finance): int {
    $rows = $team->rows(
        'SELECT shop_id, currency, rolling, fixed_reserve FROM fizzpay_balance WHERE rolling<>0 OR fixed_reserve<>0 FOR UPDATE',
    );
    $count = 0;
    foreach ($rows as $row) {
        $shop = (int) $row['shop_id'];
        $currency = $row['currency'];
        $transfer = (int) $row['rolling'] + (int) $row['fixed_reserve'];
        if ($transfer > 0) {
            $finance->post($shop, $currency, ['available' => $transfer], 'RESERVE-SUNSET', '保证金停用并入可用');
        }
        $team->rows('UPDATE fizzpay_balance SET rolling=0, fixed_reserve=0 WHERE shop_id=? AND currency=?', [$shop, $currency]);
        $count++;
    }

    return $count;
});

$team->rows("DELETE FROM system_menu WHERE node='fizzpay/treasury/index' AND params='page=reserve'");
$team->rows("DELETE FROM system_menu WHERE node='fizzpayadmin/treasury/reserve'");
$team->rows("DELETE FROM system_auth_node WHERE node='fizzpayadmin/treasury/reserve'");
$team->rows('UPDATE fizzpay_reserve_hold SET remaining=0 WHERE remaining>0');

$roles = 0;
foreach ($team->rows('SELECT id, permissions FROM team_role') as $row) {
    $perms = json_decode($row['permissions'], true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($perms)) {
        continue;
    }
    $next = array_values(array_filter($perms, static fn ($p): bool => !in_array($p, ['reserve', 'reserve_apply'], true)));
    if ($next === $perms) {
        continue;
    }
    $team->rows('UPDATE team_role SET permissions=? WHERE id=?', [json_encode($next, JSON_THROW_ON_ERROR), (int) $row['id']]);
    $roles++;
}

echo "merged_balances={$merged} team_roles={$roles}\n";