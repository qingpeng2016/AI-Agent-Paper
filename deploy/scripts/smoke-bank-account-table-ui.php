<?php

declare(strict_types=1);

/**
 * 提现账号弹窗表格结构（列宽 / 操作列不与审核状态重叠）
 */
$root = dirname(__DIR__, 2);
$html = @file_get_contents($root . '/front/web-pc/app/fizzpay/view/treasury/bank-accounts.php') ?: '';
$css = @file_get_contents($root . '/front/web-pc/public/static/extra/fizzpay-console.css') ?: '';
$ok = true;
foreach (['bank-account-grid', 'bank-account-grid-actions', 'grid-template-columns'] as $needle) {
    if (!str_contains($html . $css, $needle)) {
        fwrite(STDERR, "missing: {$needle}\n");
        $ok = false;
    }
}
if (!str_contains($html, 'bank-account-grid-head')) {
    fwrite(STDERR, "missing: bank-account-grid-head\n");
    $ok = false;
}
echo $ok ? "ok=1 bank-account-table-ui\n" : "ok=0 bank-account-table-ui\n";
exit($ok ? 0 : 1);