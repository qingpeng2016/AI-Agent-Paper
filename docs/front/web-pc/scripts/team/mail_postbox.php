<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use app\fizzpay\service\Database;
use app\fizzpay\service\MailPostbox;

$options = getopt('', ['api-key:', 'from:', 'team-url:', 'local-dir:', 'show']);
$pdo = Database::connect();
MailPostbox::ensureSchema($pdo);

if (isset($options['show'])) {
    $row = $pdo->query('SELECT provider,from_address,team_public_url,local_mail_dir,active,(resend_api_key IS NOT NULL AND resend_api_key<>\'\') AS has_key,changed_at FROM fizzpay_mail_postbox WHERE id=1')->fetch();
    if (!$row) {
        fwrite(STDERR, "邮局配置不存在\n");
        exit(1);
    }
    echo "provider: {$row['provider']}\n";
    echo "from: {$row['from_address']}\n";
    echo "team_public_url: {$row['team_public_url']}\n";
    echo "local_mail_dir: {$row['local_mail_dir']}\n";
    echo 'api_key: ' . ($row['has_key'] ? '已配置（加密存储）' : '未配置') . "\n";
    echo "active: {$row['active']}\n";
    echo "changed_at: {$row['changed_at']}\n";
    exit(0);
}

$apiKey = (string) ($options['api-key'] ?? '');
$from = (string) ($options['from'] ?? 'FizzPay <onboarding@resend.dev>');
$teamUrl = (string) ($options['team-url'] ?? '');
$localDir = (string) ($options['local-dir'] ?? '');

if ($apiKey === '' || $teamUrl === '') {
    fwrite(STDERR, "用法: php mail_postbox.php --api-key=re_... --team-url=https://example.com/team.php [--from='FizzPay <onboarding@resend.dev>'] [--local-dir=]\n");
    fwrite(STDERR, "查看: php mail_postbox.php --show\n");
    exit(1);
}

MailPostbox::save($pdo, $apiKey, $from, $teamUrl, $localDir);
echo "邮局配置已写入 fizzpay_mail_postbox（id=1，API Key 已加密）。\n";