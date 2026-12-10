<?php

declare(strict_types=1);

$host = getenv('DB_HOST') ?: '127.0.0.1';
$port = getenv('DB_PORT') ?: '3306';
$db = getenv('DB_DATABASE') ?: '';
$user = getenv('DB_USERNAME') ?: '';
$pass = getenv('DB_PASSWORD') ?: '';
if ($db === '' || $user === '') {
    fwrite(STDERR, "missing DB env\n");
    exit(1);
}

$pdo = new PDO(
    "mysql:host={$host};port={$port};dbname={$db};charset=utf8mb4",
    $user,
    $pass,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC],
);
$pdo->exec("SET time_zone = '+00:00'");

$banks = $pdo->query(
    "SELECT b.id,b.shop_id,b.rail,b.currency,b.country,b.bank,b.holder,b.tail,b.evidence,b.status,b.reason,
            CONCAT(s.name, ' · ', s.code) AS shop_label
     FROM fizzpay_bank_account b
     INNER JOIN team_shop s ON s.id = b.shop_id
     ORDER BY (b.status = 'PENDING') DESC, b.id DESC"
)->fetchAll();

$choices = [];
foreach ($pdo->query('SELECT id, CONCAT(name, " · ", code) AS label FROM team_shop ORDER BY id') as $row) {
    $choices[(int) $row['id']] = (string) $row['label'];
}

$escape = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$title = '提现账户审核';
$page = 'bank';
$shop = 0;
$currency = 'USD';
$csrf = 'smoke-csrf';
$error = '';
$notice = '';
$url = static fn (array $data = []): string => '/fizzpayadmin/treasury/bank.html?' . http_build_query($data + ['panel' => '1', 'shop' => 0]);

ob_start();
require dirname(__DIR__, 2) . '/front/web-pc/app/fizzpayadmin/view/layout/start.php';
require dirname(__DIR__, 2) . '/front/web-pc/app/fizzpayadmin/view/treasury/index.php';
require dirname(__DIR__, 2) . '/front/web-pc/app/fizzpayadmin/view/layout/end.php';
$html = ob_get_clean();

$out = dirname(__DIR__, 2) . '/front/web-pc/public/static/ops-bank-review-live-render.html';
file_put_contents($out, $html);
echo 'wrote=' . $out . ' bytes=' . strlen($html) . PHP_EOL;
foreach (['全部商户', 'data-ops-review-approve', 'data-ops-review-reject', 'tag-state-draft', 'tag-state-on', 'tag-state-off', '请先维护', '审核原因<input'] as $n) {
    echo (str_contains($html, $n) ? 'Y' : 'N') . "\t{$n}\n";
}
