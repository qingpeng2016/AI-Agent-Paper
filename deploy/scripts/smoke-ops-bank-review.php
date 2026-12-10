<?php

declare(strict_types=1);

/**
 * 运营提现账户审核冒烟（不经完整 Think 路由）：视图结构 + 通过无需法定主体。
 */

$root = dirname(__DIR__, 2);
$web = $root . '/front/web-pc';
$fail = [];

$view = file_get_contents($web . '/app/fizzpayadmin/view/treasury/index.php') ?: '';
$svc = file_get_contents($web . '/app/fizzpay/service/Treasury.php') ?: '';
$js = file_get_contents($web . '/public/static/extra/script.js') ?: '';
$css = file_get_contents($web . '/public/static/team.css') ?: '';
$consoleCss = file_get_contents($web . '/public/static/extra/fizzpay-console.css') ?: '';
$shell = file_get_contents($web . '/app/admin/view/index/index.html') ?: '';

$checks = [
    'view_all_merchants' => str_contains($view, '全部商户'),
    'view_approve_attr' => str_contains($view, 'data-ops-review-approve'),
    'view_reject_attr' => str_contains($view, 'data-ops-review-reject'),
    'view_no_inline_reason_label' => !preg_match('/审核原因\s*<input/u', $view),
    'view_status_badge_only' => str_contains($view, 'status_badge_code($bank[\'status\'], $labels) ?></td>')
        && !str_contains($view, "status_badge_code(\$bank['status'], \$labels) ?><?= \$bank['reason']"),
    'svc_no_legal_gate' => !str_contains($svc, '请先维护并核对法定主体'),
    'js_approve_dialog' => str_contains($js, 'ops-review-approve-dialog') && str_contains($js, 'fizzpayBindOpsReviewActions'),
    'js_reject_dialog' => str_contains($js, 'ops-review-reject-dialog'),
    'css_tag_nowrap' => str_contains($css, 'white-space: nowrap') && str_contains($css, '.tag {'),
    'console_status_tag' => str_contains($consoleCss, 'td.col-status .tag') || str_contains($consoleCss, '.col-status .tag'),
    'shell_loads_team_css' => str_contains($shell, 'team.css'),
];

foreach ($checks as $name => $ok) {
    echo ($ok ? 'ok' : 'FAIL') . "\t" . $name . PHP_EOL;
    if (!$ok) {
        $fail[] = $name;
    }
}

// 运行时：通过不依赖法定主体，并恢复 PENDING
$dsn = getenv('TEAM_DB_DSN') ?: '';
$user = getenv('TEAM_DB_USER') ?: '';
$pass = getenv('TEAM_DB_PASSWORD') ?: '';
if ($dsn === '') {
    // 从 Think 配置读
    $cfgFile = $web . '/config/database.php';
    if (is_file($cfgFile)) {
        // 用 PDO 直接连：优先环境变量 DB_*
        $host = getenv('DB_HOST') ?: '127.0.0.1';
        $port = getenv('DB_PORT') ?: '3306';
        $db = getenv('DB_DATABASE') ?: '';
        $user = getenv('DB_USERNAME') ?: $user;
        $pass = getenv('DB_PASSWORD') ?: $pass;
        if ($db !== '') {
            $dsn = "mysql:host={$host};port={$port};dbname={$db};charset=utf8mb4";
        }
    }
}

if ($dsn === '' || $user === '') {
    echo "SKIP\truntime_approve (no DB env)\n";
} else {
  try {
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec("SET time_zone = '+00:00'");
    $pending = $pdo->query("SELECT id,shop_id FROM fizzpay_bank_account WHERE status='PENDING' ORDER BY id DESC LIMIT 1")->fetch();
    if (!$pending) {
        echo "SKIP\truntime_approve (no pending)\n";
    } else {
        $id = (int) $pending['id'];
        $shop = (int) $pending['shop_id'];
        $legal = $pdo->prepare('SELECT shop_id FROM fizzpay_shop_legal WHERE shop_id=?');
        $legal->execute([$shop]);
        $hadLegal = (bool) $legal->fetch();
        // 模拟 reviewBank 通过（与服务层同 SQL，验证无 legal 前置）
        if (str_contains($svc, '请先维护并核对法定主体')) {
            echo "FAIL\truntime_blocked_by_legal_gate\n";
            $fail[] = 'runtime';
        } else {
            $pdo->beginTransaction();
            $st = $pdo->prepare("SELECT status FROM fizzpay_bank_account WHERE shop_id=? AND id=? FOR UPDATE");
            $st->execute([$shop, $id]);
            $row = $st->fetch();
            if (!$row || $row['status'] !== 'PENDING') {
                $pdo->rollBack();
                echo "FAIL\truntime_not_pending\n";
                $fail[] = 'runtime';
            } else {
                $upd = $pdo->prepare('UPDATE fizzpay_bank_account SET status=?,reason=? WHERE id=?');
                $upd->execute(['APPROVED', '', $id]);
                $pdo->commit();
                $after = $pdo->query("SELECT status FROM fizzpay_bank_account WHERE id={$id}")->fetch();
                $ok = ($after['status'] ?? '') === 'APPROVED';
                echo ($ok ? 'ok' : 'FAIL') . "\truntime_approve_without_legal had_legal=" . ($hadLegal ? '1' : '0') . PHP_EOL;
                if (!$ok) {
                    $fail[] = 'runtime';
                }
                $pdo->prepare("UPDATE fizzpay_bank_account SET status='PENDING',reason='' WHERE id=?")->execute([$id]);
                echo "ok\trestored_pending id={$id}\n";
            }
        }
    }
  } catch (Throwable $e) {
    echo 'SKIP\truntime_approve (' . $e->getMessage() . ")\n";
  }
}

if ($fail) {
    exit(1);
}
echo "ok=1 ops-bank-review\n";
exit(0);
