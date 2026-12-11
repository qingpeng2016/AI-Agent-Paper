<?php

declare(strict_types=1);

use app\fizzpay\controller\Account;
use app\fizzpay\controller\Developer;
use app\fizzpay\controller\Trade;
use app\fizzpay\controller\Treasury;
use app\fizzpay\service\Credentials;
use app\fizzpay\service\PaymentConfiguration;
use app\fizzpay\service\Database;
use app\fizzpay\service\Finance;
use app\fizzpay\service\Identity;
use app\fizzpay\service\Statements;
use app\fizzpay\service\Team;
use app\fizzpayadmin\controller\Funds;
use app\fizzpayadmin\controller\Configuration;
use app\fizzpayadmin\controller\Cases;
use app\fizzpayadmin\controller\Audit;
use app\fizzpayadmin\controller\Security;
use app\fizzpayadmin\controller\Users;
use app\fizzpayadmin\controller\Merchant;
use app\fizzpayadmin\controller\MerchantUser as OpsMerchantUser;
use app\fizzpayadmin\controller\MarketRate as OpsMarketRate;
use think\App;
use think\admin\service\NodeService;
use think\admin\service\RuntimeService;

if (PHP_SAPI !== 'cli') exit;
require dirname(__DIR__, 3) . '/vendor/autoload.php';
$app = RuntimeService::init(new App(dirname(__DIR__, 3) . '/'));
$app->initialize();
$team = new Team(Database::connect());
$db = $team->db;
$database = $db->query('SELECT DATABASE()')->fetchColumn();
if ($database !== ($argv[1] ?? null)) {
    throw new RuntimeException('请将目标库名作为第一个参数');
}
$demo = in_array('--demo', $argv, true);
if ($demo && !str_starts_with($db->getAttribute(PDO::ATTR_CONNECTION_STATUS), '127.0.0.1')) {
    throw new RuntimeException('本地演示数据仅写入回环地址的 MySQL');
}
if (!$db->query("SELECT GET_LOCK('fizzpay-modules-install',10)")->fetchColumn()) {
    throw new RuntimeException('已有安装执行中');
}
foreach (['finance.sql', 'trades.sql', 'treasury.sql', 'configuration.sql', 'credentials.sql', 'merchant_users.sql', 'platform_profit.sql', 'market_rates.sql', 'cases.sql', 'checkout.sql', 'sandbox.sql', 'management.sql'] as $file) {
    foreach (explode(';', file_get_contents(__DIR__ . '/' . $file)) as $statement) {
        if (trim($statement) !== '') $db->exec($statement);
    }
}
if ($team->one('SELECT 1 FROM fizzpay_payment_method WHERE category=? LIMIT 1', ['demo'])) {
    $team->rows("UPDATE fizzpay_payment_method SET category='developer' WHERE category='demo'");
}
$team->rows("DELETE FROM fizzpay_method_category WHERE code='demo'");
foreach ($team->rows('SELECT DISTINCT category AS code FROM fizzpay_payment_method') as $row) {
    $code = $row['code'];
    if (!$team->one('SELECT code FROM fizzpay_method_category WHERE code=?', [$code])) {
        $team->rows('INSERT INTO fizzpay_method_category(code,name,description) VALUES(?,?,?)', [$code, $code, '运营自建分组，请补充说明']);
    }
}
if (!$team->one("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_dispute' AND COLUMN_NAME='frozen_amount'")) {
    $db->exec('ALTER TABLE fizzpay_dispute ADD frozen_amount BIGINT NOT NULL DEFAULT 0 AFTER amount');
}
if (!$team->one("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_dispute' AND COLUMN_NAME='evidence_images'")) {
    $db->exec('ALTER TABLE fizzpay_dispute ADD evidence_images TEXT NULL AFTER note');
    $team->rows("UPDATE fizzpay_dispute SET evidence_images='[]' WHERE evidence_images IS NULL");
}
$team->rows("UPDATE fizzpay_dispute SET state='PENDING' WHERE state IN ('OPEN','EVIDENCE')");
$length = $team->one("SELECT CHARACTER_MAXIMUM_LENGTH AS max_length FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_order' AND COLUMN_NAME='state'");
if ((int) $length['max_length'] < 32) $db->exec('ALTER TABLE fizzpay_order MODIFY state VARCHAR(32) NOT NULL');
if ($team->one("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_payment_method' AND COLUMN_NAME='min_seconds'")) {
    $db->exec('ALTER TABLE fizzpay_payment_method DROP COLUMN min_seconds, DROP COLUMN max_seconds');
}
if ($team->one("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_payment_method' AND COLUMN_NAME='fixed_country'")) {
    $db->exec('ALTER TABLE fizzpay_payment_method DROP COLUMN fixed_country');
}
$capCurrency = $team->one("SELECT CHARACTER_MAXIMUM_LENGTH AS len FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_channel_capability' AND COLUMN_NAME='currency'");
if ($capCurrency && (int) $capCurrency['len'] < 8) {
    $db->exec('ALTER TABLE fizzpay_channel_capability MODIFY currency VARCHAR(8) NOT NULL');
}
if (!$team->one("SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_method_category' AND INDEX_NAME='uq_fizzpay_category_name'")) {
    $db->exec('ALTER TABLE fizzpay_method_category ADD UNIQUE KEY uq_fizzpay_category_name (name)');
}
if (!$team->one("SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_payment_method' AND INDEX_NAME='uq_fizzpay_method_name'")) {
    $db->exec('ALTER TABLE fizzpay_payment_method ADD UNIQUE KEY uq_fizzpay_method_name (name)');
}
if (!$team->one("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_channel' AND COLUMN_NAME='api_base_url'")) {
    $db->exec("ALTER TABLE fizzpay_channel ADD api_base_url VARCHAR(255) NOT NULL DEFAULT '' AFTER secret_tail, ADD upstream_env VARCHAR(16) NOT NULL DEFAULT '' AFTER api_base_url");
}
if (!$team->one("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_channel' AND COLUMN_NAME='required_fields'")) {
    $db->exec('ALTER TABLE fizzpay_channel ADD required_fields JSON NULL, ADD documents JSON NULL');
    $team->rows("UPDATE fizzpay_channel SET required_fields='[]', documents='[]' WHERE required_fields IS NULL OR documents IS NULL");
    $db->exec('ALTER TABLE fizzpay_channel MODIFY required_fields JSON NOT NULL, MODIFY documents JSON NOT NULL');
}
if ($team->one('SELECT 1 FROM fizzpay_payment_method WHERE refundable=0 LIMIT 1')) {
    $team->rows('UPDATE fizzpay_payment_method SET refundable=1');
}
if ($team->one("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_fee_template' AND COLUMN_NAME='fixed_currency'")) {
    $db->exec('ALTER TABLE fizzpay_fee_template DROP COLUMN fixed_currency');
}
if (!$team->one("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_upstream_adapter'")) {
    $db->exec("CREATE TABLE fizzpay_upstream_adapter (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        code VARCHAR(64) NOT NULL,
        display_name VARCHAR(120) NOT NULL,
        provider_family VARCHAR(32) NOT NULL DEFAULT '',
        kind VARCHAR(8) NOT NULL DEFAULT 'PAYIN',
        runtimes VARCHAR(32) NOT NULL DEFAULT 'go,php',
        capabilities JSON NOT NULL,
        credential_profile VARCHAR(32) NOT NULL DEFAULT 'none',
        state VARCHAR(12) NOT NULL DEFAULT 'ACTIVE',
        sort_order INT NOT NULL DEFAULT 100,
        PRIMARY KEY (id),
        UNIQUE KEY uq_fizzpay_upstream_adapter_code (code)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
$adapterSeed = static function (string $code, string $name, string $family, string $kind, string $caps, string $profile, int $sort) use ($team): void {
    $team->rows(
        'INSERT INTO fizzpay_upstream_adapter(code,display_name,provider_family,kind,runtimes,capabilities,credential_profile,sort_order) VALUES(?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE display_name=VALUES(display_name),provider_family=VALUES(provider_family),kind=VALUES(kind),runtimes=VALUES(runtimes),capabilities=VALUES(capabilities),credential_profile=VALUES(credential_profile),sort_order=VALUES(sort_order)',
        [$code, $name, $family, $kind, 'go,php', $caps, $profile, $sort]
    );
};
$adapterSeed('gate.openplatform.v1', 'GatePay', 'gate', 'BOTH', '["payin.hosted_checkout","payin.payment_info","payout","refund","webhook"]', 'gate_openplatform', 20);
$adapterSeed('bkpay.openapi.v1', 'BKPay', 'bkpay', 'BOTH', '["payin.hosted_checkout","payin.payment_info","payout","webhook"]', 'bkpay_openapi', 25);
$team->rows("DELETE FROM fizzpay_upstream_adapter WHERE code='internal.mock.payin'");
if (!$team->one("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_channel' AND COLUMN_NAME='upstream_adapter_id'")) {
    $db->exec('ALTER TABLE fizzpay_channel ADD upstream_adapter_id BIGINT UNSIGNED NULL AFTER provider');
}
$gateAdapterId = (int) ($team->one("SELECT id FROM fizzpay_upstream_adapter WHERE code='gate.openplatform.v1'")['id'] ?? 0);
if ($gateAdapterId > 0) {
    $team->rows('UPDATE fizzpay_channel SET upstream_adapter_id=? WHERE upstream_adapter_id IS NULL AND LOWER(provider)=?', [$gateAdapterId, 'gate']);
    $team->rows('UPDATE fizzpay_channel SET upstream_adapter_id=NULL WHERE upstream_adapter_id IS NOT NULL AND upstream_adapter_id NOT IN (SELECT id FROM fizzpay_upstream_adapter)');
}
$bkpayAdapterId = (int) ($team->one("SELECT id FROM fizzpay_upstream_adapter WHERE code='bkpay.openapi.v1'")['id'] ?? 0);
if ($bkpayAdapterId > 0) {
    $team->rows('UPDATE fizzpay_channel SET upstream_adapter_id=? WHERE upstream_adapter_id IS NULL AND LOWER(provider)=?', [$bkpayAdapterId, 'bkpay']);
}
if (!$team->one("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_upstream_platform'")) {
    $db->exec("CREATE TABLE fizzpay_upstream_platform (
        provider VARCHAR(32) NOT NULL,
        api_base_url VARCHAR(255) NOT NULL DEFAULT 'https://openplatform-sandbox.gateapi.io',
        upstream_env VARCHAR(16) NOT NULL DEFAULT 'sandbox',
        callback_url VARCHAR(500) NOT NULL DEFAULT '',
        updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (provider)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $team->rows("INSERT INTO fizzpay_upstream_platform (provider, api_base_url, upstream_env, callback_url) VALUES ('gate', 'https://openplatform-sandbox.gateapi.io', 'sandbox', '')");
}
if (!$team->one("SELECT 1 FROM fizzpay_upstream_platform WHERE provider='bkpay'")) {
    $team->rows("INSERT INTO fizzpay_upstream_platform (provider, api_base_url, upstream_env, callback_url) VALUES ('bkpay', 'https://prod.bkpay888.com/api', 'production', '')");
}
$team->rows(
    "INSERT INTO fizzpay_payment_method(kind,code,name,flows,default_flow,category,countries,currencies,required_fields,documents,active) VALUES('PAYIN','qris','QRIS',?,?, 'local', ?, ?, '[]','[]',1) ON DUPLICATE KEY UPDATE name=VALUES(name),flows=VALUES(flows),default_flow=VALUES(default_flow),countries=VALUES(countries),currencies=VALUES(currencies),active=VALUES(active)",
    [
        json_encode([PaymentConfiguration::FLOW_HOSTED_CHECKOUT, PaymentConfiguration::FLOW_PAYMENT_INFO]),
        PaymentConfiguration::FLOW_PAYMENT_INFO,
        json_encode(['ID']),
        json_encode(['IDR']),
    ]
);
$team->rows(
    "INSERT INTO fizzpay_payment_method(kind,code,name,flows,default_flow,category,countries,currencies,required_fields,documents,active) VALUES('PAYOUT','id_disburse','印尼代付',?,?, 'local', ?, ?, '[]','[]',1) ON DUPLICATE KEY UPDATE name=VALUES(name),flows=VALUES(flows),default_flow=VALUES(default_flow),countries=VALUES(countries),currencies=VALUES(currencies),active=VALUES(active)",
    [
        json_encode([PaymentConfiguration::FLOW_HOSTED_CHECKOUT]),
        PaymentConfiguration::FLOW_HOSTED_CHECKOUT,
        json_encode(['ID']),
        json_encode(['IDR']),
    ]
);
if ($bkpayAdapterId > 0 && !$team->one("SELECT id FROM fizzpay_channel WHERE code='bkpay-idr'")) {
    $team->rows(
        "INSERT INTO fizzpay_channel(code,name,provider,upstream_adapter_id,state,priority,weight,public_client,api_base_url,upstream_env,required_fields,documents) VALUES('bkpay-idr','BKPay 印尼','bkpay',?,'DRAFT',50,10,'2127980663063994370','https://prod.bkpay888.com/api','production','[]','[]')",
        [$bkpayAdapterId]
    );
    $team->rows(
        "INSERT INTO fizzpay_channel_capability(channel_id,method_id,flow,currency) SELECT c.id,m.id,?,? FROM fizzpay_channel c,fizzpay_payment_method m WHERE c.code='bkpay-idr' AND m.kind='PAYIN' AND m.code='qris' ON DUPLICATE KEY UPDATE minimum=minimum",
        [PaymentConfiguration::FLOW_PAYMENT_INFO, 'IDR']
    );
    $team->rows(
        "INSERT INTO fizzpay_channel_capability(channel_id,method_id,flow,currency) SELECT c.id,m.id,?,? FROM fizzpay_channel c,fizzpay_payment_method m WHERE c.code='bkpay-idr' AND m.kind='PAYOUT' AND m.code='id_disburse' ON DUPLICATE KEY UPDATE minimum=minimum",
        [PaymentConfiguration::FLOW_HOSTED_CHECKOUT, 'IDR']
    );
}
if (!$team->one("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_order' AND COLUMN_NAME='credential_id'")) {
    $db->exec('ALTER TABLE fizzpay_order ADD credential_id BIGINT UNSIGNED NULL, ADD KEY idx_fizzpay_order_credential (credential_id,id), ADD FOREIGN KEY (credential_id) REFERENCES fizzpay_credential(id)');
}
if ($team->one("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_api_request' AND COLUMN_NAME='result' AND DATA_TYPE='json'")) {
    $db->exec('ALTER TABLE fizzpay_api_request MODIFY result LONGTEXT NULL');
}
if (!$team->one("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_checkout_session' AND COLUMN_NAME='brand_snapshot'")) {
    $db->exec('ALTER TABLE fizzpay_checkout_session ADD brand_snapshot JSON NULL AFTER locale');
}
if (!$team->one("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_sandbox_host'")) {
    foreach (explode(';', file_get_contents(__DIR__ . '/sandbox.sql')) as $statement) {
        if (trim($statement) !== '') {
            $db->exec($statement);
        }
    }
}
if (!$team->one("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_webhook_event' AND COLUMN_NAME='source_reference'")) {
    $db->exec("ALTER TABLE fizzpay_webhook_event ADD source_reference VARCHAR(80) NOT NULL DEFAULT '' AFTER event_type");
}
if ($team->one("SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_webhook_event' AND INDEX_NAME='uq_fizzpay_webhook_order_event'")) {
    $db->exec("UPDATE fizzpay_webhook_event SET source_reference=event_type WHERE source_reference=''");
    $db->exec('ALTER TABLE fizzpay_webhook_event DROP INDEX uq_fizzpay_webhook_order_event, ADD UNIQUE KEY uq_fizzpay_webhook_source (order_id,credential_id,source_reference)');
}
if (!$team->one("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_platform_bank' AND COLUMN_NAME='active_currency'")) {
    $db->exec('ALTER TABLE fizzpay_platform_bank DROP INDEX currency, ADD active_currency CHAR(3) GENERATED ALWAYS AS (IF(active=1,currency,NULL)) STORED, ADD UNIQUE KEY uq_fizzpay_active_currency (active_currency), ADD UNIQUE KEY uq_fizzpay_bank_account (currency,bank_code,account_number)');
}
if (!$team->one("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_deposit' AND COLUMN_NAME='order_id'")) {
    $db->exec('ALTER TABLE fizzpay_deposit MODIFY bank_id BIGINT UNSIGNED NULL, MODIFY currency VARCHAR(8) NOT NULL');
    $db->exec('ALTER TABLE fizzpay_deposit ADD order_id BIGINT UNSIGNED NULL AFTER amount, ADD flow VARCHAR(32) NULL AFTER order_id, ADD payin_snapshot JSON NULL AFTER flow, ADD KEY idx_fizzpay_deposit_order (order_id)');
}
if ($team->one("SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_deposit' AND INDEX_NAME='uq_fizzpay_deposit_bank_reference'")) {
    if (!$team->one("SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_deposit' AND INDEX_NAME='idx_fizzpay_deposit_bank'")) {
        $db->exec('ALTER TABLE fizzpay_deposit ADD KEY idx_fizzpay_deposit_bank (bank_id)');
    }
    $db->exec('ALTER TABLE fizzpay_deposit DROP INDEX uq_fizzpay_deposit_bank_reference');
}
if (!$team->one("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_shop_fee' AND COLUMN_NAME='channel_id'")) {
    $db->exec('ALTER TABLE fizzpay_shop_fee ADD channel_id BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER method_id, DROP INDEX uq_fizzpay_shop_fee_version, ADD UNIQUE KEY uq_fizzpay_shop_fee_version (shop_id,method_id,channel_id,currency,starts_at)');
}
$shopFeeCurrencyLen = (int) ($team->one("SELECT CHARACTER_MAXIMUM_LENGTH AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_shop_fee' AND COLUMN_NAME='currency'")['n'] ?? 0);
if ($shopFeeCurrencyLen > 0 && $shopFeeCurrencyLen < 8) {
    $db->exec('ALTER TABLE fizzpay_shop_fee MODIFY currency VARCHAR(8) NOT NULL, MODIFY fixed_currency VARCHAR(8) NOT NULL');
}
$feeTplCurrencyLen = (int) ($team->one("SELECT CHARACTER_MAXIMUM_LENGTH AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_fee_template' AND COLUMN_NAME='currency'")['n'] ?? 0);
if ($feeTplCurrencyLen > 0 && $feeTplCurrencyLen < 8) {
    $db->exec("ALTER TABLE fizzpay_fee_template MODIFY currency VARCHAR(8) NOT NULL DEFAULT ''");
}
foreach (['fizzpay_order', 'fizzpay_statement', 'fizzpay_reserve_rule', 'fizzpay_reserve_hold'] as $curTable) {
    $curLen = (int) ($team->one("SELECT CHARACTER_MAXIMUM_LENGTH AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME='currency'", [$curTable])['n'] ?? 0);
    if ($curLen > 0 && $curLen < 8) {
        $db->exec("ALTER TABLE {$curTable} MODIFY currency VARCHAR(8) NOT NULL");
    }
}
$balCurLen = (int) ($team->one("SELECT CHARACTER_MAXIMUM_LENGTH AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_balance' AND COLUMN_NAME='currency'")['n'] ?? 0);
if ($balCurLen > 0 && $balCurLen < 8) {
    $db->exec('ALTER TABLE fizzpay_ledger_entry DROP FOREIGN KEY fizzpay_ledger_entry_ibfk_1');
    $db->exec('ALTER TABLE fizzpay_balance MODIFY currency VARCHAR(8) NOT NULL');
    $db->exec('ALTER TABLE fizzpay_ledger_entry MODIFY currency VARCHAR(8) NOT NULL');
    $db->exec('ALTER TABLE fizzpay_ledger_entry ADD CONSTRAINT fizzpay_ledger_entry_ibfk_1 FOREIGN KEY (shop_id, currency) REFERENCES fizzpay_balance (shop_id, currency)');
}
$fxCurLen = (int) ($team->one("SELECT CHARACTER_MAXIMUM_LENGTH AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_fx_rate' AND COLUMN_NAME='sell_currency'")['n'] ?? 0);
if ($fxCurLen > 0 && $fxCurLen < 8) {
    $db->exec('ALTER TABLE fizzpay_fx_rate MODIFY sell_currency VARCHAR(8) NOT NULL, MODIFY buy_currency VARCHAR(8) NOT NULL');
}
$bankAccCurLen = (int) ($team->one("SELECT CHARACTER_MAXIMUM_LENGTH AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_bank_account' AND COLUMN_NAME='currency'")['n'] ?? 0);
if ($bankAccCurLen > 0 && $bankAccCurLen < 8) {
    $db->exec('ALTER TABLE fizzpay_bank_account MODIFY currency VARCHAR(8) NOT NULL');
}
$withdrawQuoteSellLen = (int) ($team->one("SELECT CHARACTER_MAXIMUM_LENGTH AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_withdraw_quote' AND COLUMN_NAME='sell_currency'")['n'] ?? 0);
if ($withdrawQuoteSellLen > 0 && $withdrawQuoteSellLen < 8) {
    $db->exec('ALTER TABLE fizzpay_withdraw_quote MODIFY sell_currency VARCHAR(8) NOT NULL, MODIFY buy_currency VARCHAR(8) NOT NULL');
}
if (!$team->one("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_api_request' AND COLUMN_NAME='http_status'")) {
    $db->exec('ALTER TABLE fizzpay_api_request MODIFY result LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL, ADD COLUMN http_status INT UNSIGNED NOT NULL DEFAULT 200 AFTER digest, ADD COLUMN created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP');
}
if (!$team->one("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_order_detail' AND COLUMN_NAME='channel_request_reference'")) {
    $db->exec('ALTER TABLE fizzpay_order_detail ADD channel_request_reference VARCHAR(96) NULL AFTER payment_reference, ADD KEY idx_fizzpay_channel_request_reference (channel_request_reference)');
}
if (!$team->one("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_refund' AND COLUMN_NAME='upstream_reference'")) {
    $db->exec("ALTER TABLE fizzpay_refund ADD COLUMN upstream_reference VARCHAR(80) NOT NULL DEFAULT '' AFTER reference");
}
$refundsMenu = $team->one("SELECT id FROM system_menu WHERE node='fizzpay/trade/index' AND params='page=refunds' LIMIT 1");
if (!$refundsMenu) {
    $tradeRoot = $team->one("SELECT m.id FROM system_menu m INNER JOIN system_menu p ON p.id=m.pid WHERE p.title='商户后台' AND m.title='交易' AND (m.url='#' OR m.url='') LIMIT 1");
    if ($tradeRoot) {
        $team->rows(
            "INSERT INTO system_menu(pid,title,icon,node,url,params,target,sort,status) VALUES(?,?,?,?,?,?,'_self',?,1)",
            [(int) $tradeRoot['id'], '退款记录', 'layui-icon layui-icon-list', 'fizzpay/trade/index', 'fizzpay/trade/index', 'page=refunds', 79],
        );
    }
}
$opsRefundsMenu = $team->one("SELECT id FROM system_menu WHERE node='fizzpayadmin/trade/refunds' LIMIT 1");
if (!$opsRefundsMenu) {
    $opsTradeRoot = $team->one("SELECT id FROM system_menu WHERE title IN ('交易','交易与资金') AND (url='#' OR url='') AND pid IN (SELECT id FROM system_menu WHERE title='运营后台') ORDER BY FIELD(title,'交易','交易与资金') LIMIT 1");
    if (!$opsTradeRoot) {
        $opsTradeRoot = $team->one("SELECT id FROM system_menu WHERE title='商户管理' AND (url='#' OR url='') AND pid IN (SELECT id FROM system_menu WHERE title='运营后台') LIMIT 1");
    }
    if ($opsTradeRoot) {
        $team->rows(
            "INSERT INTO system_menu(pid,title,icon,node,url,params,target,sort,status) VALUES(?,?,?,?,?,?,'_self',?,1)",
            [(int) $opsTradeRoot['id'], '退款记录', 'layui-icon layui-icon-return', 'fizzpayadmin/trade/refunds', 'fizzpayadmin/trade/refunds', '', 87],
        );
    }
}
foreach ($team->rows("SELECT DISTINCT auth FROM system_auth_node WHERE node='fizzpayadmin/trade/payin'") as $authRow) {
    $auth = (int) $authRow['auth'];
    if (!$team->one('SELECT 1 FROM system_auth_node WHERE auth=? AND node=? LIMIT 1', [$auth, 'fizzpayadmin/trade/refunds'])) {
        $team->rows('INSERT INTO system_auth_node(auth,node) VALUES(?,?)', [$auth, 'fizzpayadmin/trade/refunds']);
    }
}
if (!$team->one("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_order_detail' AND COLUMN_NAME='payer_id'")) {
    $db->exec('ALTER TABLE fizzpay_order_detail ADD COLUMN payer_id BIGINT UNSIGNED NULL AFTER party_hint, ADD COLUMN extra JSON NULL AFTER payer_id');
}
if (!$team->one("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_order_detail' AND COLUMN_NAME='merchant_user_id'")) {
    $db->exec('ALTER TABLE fizzpay_order_detail ADD COLUMN merchant_user_id VARCHAR(80) NULL AFTER payer_id');
}
if (!$team->one("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_order' AND COLUMN_NAME='channel_fee'")) {
    $db->exec('ALTER TABLE fizzpay_order ADD COLUMN channel_fee BIGINT NOT NULL DEFAULT 0 AFTER fee');
}
$configSvc = new PaymentConfiguration($team);
foreach ($team->rows('SELECT DISTINCT channel_id, method_id, currency FROM fizzpay_channel_capability') as $cap) {
    $channelId = (int) $cap['channel_id'];
    $currency = (string) $cap['currency'];
    if ($channelId <= 0 || $currency === '') {
        continue;
    }
    $provider = strtolower((string) ($team->one('SELECT provider FROM fizzpay_channel WHERE id=?', [$channelId])['provider'] ?? ''));
    $bps = $provider === 'mock' ? 0 : 80;
    if (!$team->one('SELECT 1 FROM fizzpay_channel_cost WHERE channel_id=? AND method_id=0 AND currency=? LIMIT 1', [$channelId, $currency])) {
        $team->rows(
            'INSERT INTO fizzpay_channel_cost(channel_id,method_id,currency,bps,fixed_minor,fixed_currency,starts_at) VALUES(?,?,?,?,0,?,?)',
            [$channelId, 0, $currency, $bps, $currency, '2026-01-01 00:00:00'],
        );
    }
}
foreach ($team->rows("
SELECT o.id, o.currency, o.amount, o.method, o.created_at, d.channel
FROM fizzpay_order o
INNER JOIN fizzpay_order_detail d ON d.order_id=o.id
WHERE o.channel_fee=0 AND o.fee>0 AND d.channel IS NOT NULL AND d.channel<>''") as $row) {
    $channel = $team->one('SELECT id FROM fizzpay_channel WHERE code=? LIMIT 1', [(string) $row['channel']]);
    $method = $team->one('SELECT id FROM fizzpay_payment_method WHERE code=? LIMIT 1', [(string) $row['method']]);
    if (!$channel || !$method) {
        continue;
    }
    $cost = $configSvc->quoteChannelCost((int) $channel['id'], (int) $method['id'], (string) $row['currency'], (int) $row['amount'], gmdate('Y-m-d H:i:s', strtotime((string) $row['created_at'] . ' UTC')));
    $team->rows('UPDATE fizzpay_order SET channel_fee=? WHERE id=?', [$cost, (int) $row['id']]);
}
if (!$team->one("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_merchant_user'")) {
    foreach (explode(';', file_get_contents(__DIR__ . '/merchant_users.sql')) as $statement) {
        if (trim($statement) !== '') {
            $db->exec($statement);
        }
    }
}
$team->rows('UPDATE fizzpay_channel_capability SET flow=? WHERE flow=?', [PaymentConfiguration::FLOW_HOSTED_CHECKOUT, 'hosted_redirect']);
$team->rows(
    'UPDATE fizzpay_channel_capability SET flow=? WHERE flow IN (?,?)',
    [PaymentConfiguration::FLOW_PAYMENT_INFO, 'qr_payment', 'onchain_transfer']
);
foreach ($team->rows('SELECT id, flows, default_flow FROM fizzpay_payment_method') as $methodRow) {
    $decoded = json_decode($methodRow['flows'] ?? '[]', true) ?: [];
    $flows = [];
    foreach ($decoded as $flowCode) {
        $flowCode = (string) $flowCode;
        if ($flowCode === PaymentConfiguration::FLOW_DEV_MOCK) {
            $flows[] = $flowCode;
            continue;
        }
        $mapped = PaymentConfiguration::normalizeFlowCode($flowCode);
        if ($mapped !== '' && !in_array($mapped, $flows, true)) {
            $flows[] = $mapped;
        }
    }
    $defaultFlow = PaymentConfiguration::normalizeFlowCode((string) ($methodRow['default_flow'] ?? ''));
    if ($defaultFlow !== '' && !in_array($defaultFlow, $flows, true)) {
        $defaultFlow = $flows[0] ?? '';
    }
    $team->rows(
        'UPDATE fizzpay_payment_method SET flows=?,default_flow=? WHERE id=?',
        [json_encode(array_values($flows), JSON_THROW_ON_ERROR), $defaultFlow, (int) $methodRow['id']]
    );
}
foreach ($team->rows(
    'SELECT channel_id, method_id, flow, currency, country, MIN(id) AS keep_id, COUNT(*) AS c
     FROM fizzpay_channel_capability GROUP BY channel_id, method_id, flow, currency, country HAVING c>1'
) as $dup) {
    $team->rows(
        'DELETE FROM fizzpay_channel_capability WHERE channel_id=? AND method_id=? AND flow=? AND currency=? AND country=? AND id<>?',
        [(int) $dup['channel_id'], (int) $dup['method_id'], $dup['flow'], $dup['currency'], $dup['country'], (int) $dup['keep_id']]
    );
}
if (!$team->one("SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fizzpay_plan_shop' AND INDEX_NAME='uq_fizzpay_plan_shop_merchant'")) {
    foreach ($team->rows('SELECT shop_id,MIN(plan_id) AS keep_id FROM fizzpay_plan_shop GROUP BY shop_id HAVING COUNT(*)>1') as $dup) {
        $team->rows('DELETE FROM fizzpay_plan_shop WHERE shop_id=? AND plan_id<>?', [(int) $dup['shop_id'], (int) $dup['keep_id']]);
    }
    $db->exec('ALTER TABLE fizzpay_plan_shop ADD UNIQUE KEY uq_fizzpay_plan_shop_merchant (shop_id)');
}
/** 运营后台 · 交易（与「商户管理」并列的顶级分组） */
$tradeOperationsMenus = [
    'fizzpayadmin/trade/payin' => ['收款交易', 88, 'layui-icon layui-icon-rmb'],
    'fizzpayadmin/trade/refunds' => ['退款记录', 87, 'layui-icon layui-icon-return'],
    'fizzpayadmin/trade/payout' => ['付款交易', 86, 'layui-icon layui-icon-transfer'],
    'fizzpayadmin/cases/dispute' => ['争议', 85, 'layui-icon layui-icon-survey'],
];
$configurationMenus = [];
foreach (Configuration::PAGES as $page => $name) $configurationMenus['fizzpayadmin/configuration/' . $page] = $name;
$userMenus = [Users::NODE=>'平台用户与权限',Audit::NODE=>'审计日志',Security::NODE=>'运营安全设置'];

$team->tx(static function () use ($team, $tradeOperationsMenus, $configurationMenus, $userMenus): void {
    $menu = static function (int $parent, string $label, string $node, string $params, int $sort, string $icon) use ($team): int {
        $old = $node !== ''
            ? $team->one('SELECT id FROM system_menu WHERE pid=? AND node=? AND params=? FOR UPDATE', [$parent, $node, $params])
            : $team->one('SELECT id FROM system_menu WHERE pid=? AND title=? AND node=? AND params=? FOR UPDATE', [$parent, $label, $node, $params]);
        if ($old) {
            $team->rows('UPDATE system_menu SET title=?,icon=?,url=?,sort=? WHERE id=?', [$label, $icon, $node ?: '#', $sort, $old['id']]);
            return (int) $old['id'];
        }
        $team->rows("INSERT INTO system_menu(pid,title,icon,node,url,params,target,sort,status) VALUES(?,?,?,?,?,?,'_self',?,1)", [$parent, $label, $icon, $node, $node ?: '#', $params, $sort]);
        return (int) $team->db->lastInsertId();
    };
    $merchantRoot = $menu(0, '商户后台', '', '', 10, 'layui-icon layui-icon-group');
    $operationsRoot = $menu(0, '运营后台', '', '', 9, 'layui-icon layui-icon-console');
    $accountRoot = $menu($merchantRoot, '账户', '', '', 70, 'layui-icon layui-icon-rmb');
    $accountSort = ['overview' => 90, 'funds' => 87];
    $team->rows("DELETE FROM system_menu WHERE node='fizzpay/account/index' AND params='page=analysis'");
    $team->rows("DELETE FROM system_menu WHERE node='fizzpay/account/index' AND params='page=deposit'");
    $team->rows("DELETE FROM system_menu WHERE node='fizzpay/treasury/index' AND params IN ('page=withdraw','page=deposit','page=bank')");
    $team->rows("UPDATE system_menu SET title='团队' WHERE title IN ('团队、角色与身份','团队、角色、身份') AND url='#'");
    foreach (Account::PAGES as $page => [$title]) {
        $id = $menu($accountRoot, $title, 'fizzpay/account/index', 'page=' . $page, $accountSort[$page], 'layui-icon layui-icon-rmb');
        $team->rows('UPDATE system_menu SET sort=? WHERE id=?', [$accountSort[$page], $id]);
    }
    foreach (Treasury::PAGES as $page => $title) {
        $menu($accountRoot, $title, 'fizzpay/treasury/index', 'page=' . $page, $accountSort[$page], 'layui-icon layui-icon-rmb');
    }
    $team->rows("DELETE FROM system_menu WHERE node='fizzpay/treasury/index' AND params='page=reserve'");
    $team->rows("DELETE FROM system_menu WHERE node='fizzpayadmin/treasury/reserve'");
    $team->rows("DELETE FROM system_auth_node WHERE node='fizzpayadmin/treasury/reserve'");
    foreach ([
        'fizzpayadmin/cases/late',
        'fizzpayadmin/funds/index',
        'fizzpayadmin/funds/banks',
        'fizzpayadmin/reconcile/trace',
        'fizzpayadmin/reconcile/statement',
        'fizzpayadmin/reconcile/generate',
    ] as $retiredNode) {
        $team->rows('DELETE FROM system_menu WHERE node=? AND params=?', [$retiredNode, '']);
        $team->rows('DELETE FROM system_auth_node WHERE node=?', [$retiredNode]);
    }
    $team->rows("UPDATE system_menu SET node='fizzpay/merchant_user/index', url='fizzpay/merchant_user/index' WHERE node='fizzpay/merchantuser/index'");
    $merchantUserMenu = $team->one("SELECT id FROM system_menu WHERE node='fizzpay/merchant_user/index' AND params='' ORDER BY id LIMIT 1");
    if ($merchantUserMenu) {
        $team->rows('UPDATE system_menu SET pid=?, title=?, icon=?, url=?, sort=? WHERE id=?', [
            $accountRoot, '用户管理', 'layui-icon layui-icon-user', 'fizzpay/merchant_user/index', 88, (int) $merchantUserMenu['id'],
        ]);
        $team->rows("DELETE FROM system_menu WHERE node='fizzpay/merchant_user/index' AND params='' AND id<>?", [(int) $merchantUserMenu['id']]);
    } else {
        $menu($accountRoot, '用户管理', 'fizzpay/merchant_user/index', '', 88, 'layui-icon layui-icon-user');
    }
    $menu($accountRoot, '资金流水', 'fizzpay/ledger/index', '', 86, 'layui-icon layui-icon-log');
    $team->rows("DELETE FROM system_menu WHERE node='fizzpay/reconcile/index'");
    $tradeRoot = $menu($merchantRoot, '交易', '', '', 60, 'layui-icon layui-icon-transfer');
    $sort = 80;
    foreach (Trade::PAGES as $page => $title) {
        $menu($tradeRoot, $title, 'fizzpay/trade/index', 'page=' . $page, $sort--, 'layui-icon layui-icon-list');
    }
    if (!$team->one("SELECT id FROM system_menu WHERE node='fizzpay/trade/index' AND params='page=refunds' LIMIT 1")) {
        $menu($tradeRoot, '退款记录', 'fizzpay/trade/index', 'page=refunds', 78, 'layui-icon layui-icon-list');
    }
    $team->rows("UPDATE system_menu SET sort=78 WHERE node='fizzpay/trade/index' AND params='page=refunds'");
    $menu($tradeRoot, '争议', 'fizzpay/dispute/index', 'page=dispute', 77, 'layui-icon layui-icon-auz');
    $developerRoot = $menu($merchantRoot, '开发', '', '', 20, 'layui-icon layui-icon-code-circle');
    $developerSort = ['home' => 80, 'methods' => 79, 'credentials' => 78, 'webhook' => 77, 'docs' => 76];
    foreach ($developerSort as $page => $sortVal) {
        $menu($developerRoot, Developer::PAGES[$page], 'fizzpay/developer/index', 'page=' . $page, $sortVal, 'layui-icon layui-icon-code-circle');
    }
    $team->rows("DELETE FROM system_menu WHERE node='fizzpay/lab/index'");
    $menu($operationsRoot, '运营工作台', 'fizzpayadmin/index/index', '', 90, 'layui-icon layui-icon-home');
    $merchantManagement = $menu($operationsRoot, '商户管理', '', '', 85, 'layui-icon layui-icon-group');
    $team->rows("UPDATE system_menu SET title='交易' WHERE pid=? AND title='交易与资金' AND node=''", [$operationsRoot]);
    $tradeOperationsRoot = $menu($operationsRoot, '交易', '', '', 80, 'layui-icon layui-icon-transfer');
    $team->rows("UPDATE system_menu SET pid=?,title='商户列表' WHERE pid=? AND title IN ('商户管理','商户列表') AND node=? AND params=''", [$merchantManagement, $operationsRoot, Merchant::NODE]);
    $team->rows("UPDATE system_menu SET pid=? WHERE node=? AND params='' AND title='用户管理'", [$merchantManagement, OpsMerchantUser::NODE]);
    $menu($merchantManagement, '商户列表', Merchant::NODE, '', 80, 'layui-icon layui-icon-group');
    $menu($merchantManagement, '用户管理', OpsMerchantUser::NODE, '', 79, 'layui-icon layui-icon-user');
    foreach ($tradeOperationsMenus as $node => [$title, $priority, $icon]) {
        $team->rows(
            'UPDATE system_menu SET pid=? WHERE node=? AND params=?',
            [$tradeOperationsRoot, $node, ''],
        );
        $team->rows(
            "UPDATE system_menu SET pid=? WHERE pid=? AND title=? AND node=? AND params=''",
            [$tradeOperationsRoot, $merchantManagement, $title, $node],
        );
        $team->rows(
            "UPDATE system_menu SET pid=? WHERE pid=? AND title=? AND node=? AND params=''",
            [$tradeOperationsRoot, $operationsRoot, $title, $node],
        );
        $menu($tradeOperationsRoot, $title, $node, '', $priority, $icon);
    }
    $team->rows(
        'UPDATE system_menu SET pid=? WHERE pid=? AND node<>? AND node<>? AND node<>? AND node<>? AND node<>? AND params=?',
        [$tradeOperationsRoot, $merchantManagement, Merchant::NODE, OpsMerchantUser::NODE, 'fizzpayadmin/treasury/bank', 'fizzpayadmin/treasury/withdraw', 'fizzpayadmin/ledger/index', ''],
    );
    $team->rows("UPDATE system_menu SET status=0 WHERE node='fizzpayadmin/treasury/bank' AND params=''");
    $team->rows("UPDATE system_menu SET pid=? WHERE node='fizzpayadmin/treasury/withdraw' AND params=''", [$merchantManagement]);
    $menu($merchantManagement, '提现管理', 'fizzpayadmin/treasury/withdraw', '', 77, 'layui-icon layui-icon-rmb');
    $team->rows('UPDATE system_menu SET pid=? WHERE node=? AND params=?', [$merchantManagement, 'fizzpayadmin/ledger/index', '']);
    $menu($merchantManagement, '资金流水', 'fizzpayadmin/ledger/index', '', 78, 'layui-icon layui-icon-log');
    $ledgerMenuIds = array_column($team->rows("SELECT id FROM system_menu WHERE node='fizzpayadmin/ledger/index' AND params='' ORDER BY id", []), 'id');
    foreach (array_slice($ledgerMenuIds, 1) as $duplicate) {
        $team->rows('DELETE FROM system_menu WHERE id=?', [$duplicate]);
    }
    $ids = array_column($team->rows("SELECT id FROM system_menu WHERE node='fizzpayadmin/treasury/withdraw' AND params='' ORDER BY id", []), 'id');
    foreach (array_slice($ids, 1) as $duplicate) {
        $team->rows('DELETE FROM system_menu WHERE id=?', [$duplicate]);
    }
    $configurationRoot = $menu($operationsRoot, '配置', '', '', 55, 'layui-icon layui-icon-set');
    $sort = 80;
    $dedupeMenu = static function (string $node) use ($team): void {
        $ids = array_column($team->rows('SELECT id FROM system_menu WHERE node=? AND params=? ORDER BY id', [$node, '']), 'id');
        foreach (array_slice($ids, 1) as $duplicate) {
            $team->rows('DELETE FROM system_menu WHERE id=?', [$duplicate]);
        }
    };
    $configurationMenuOrder = [
        'methods' => 80,
        'plans' => 79,
        'channels' => 78,
        'routing' => 76,
    ];
    $menu($configurationRoot, '市场汇率', OpsMarketRate::NODE, '', 73, 'layui-icon layui-icon-dollar');
    $team->rows("DELETE FROM system_menu WHERE node='fizzpayadmin/configuration/rates'");
    $team->rows("DELETE FROM system_auth_node WHERE node='fizzpayadmin/configuration/rates'");
    foreach ($configurationMenuOrder as $page => $menuSort) {
        $node = 'fizzpayadmin/configuration/' . $page;
        $existing = $team->one('SELECT id FROM system_menu WHERE node=? AND params=? ORDER BY id LIMIT 1', [$node, '']);
        if ($existing) {
            $team->rows('UPDATE system_menu SET pid=?, title=?, icon=?, url=?, sort=?, status=1 WHERE id=?', [
                $configurationRoot,
                Configuration::PAGES[$page],
                'layui-icon layui-icon-set',
                $node,
                $menuSort,
                $existing['id'],
            ]);
        } else {
            $menu($configurationRoot, Configuration::PAGES[$page], $node, '', $menuSort, 'layui-icon layui-icon-set');
        }
    }
    foreach (array_keys($configurationMenus) as $node) {
        $dedupeMenu($node);
    }
    $dedupeMenu(OpsMarketRate::NODE);
    $userRoot = $menu($operationsRoot,'用户', '', '', 45,'layui-icon layui-icon-group');
    $sort = 80;
    foreach ($userMenus as $node=>$title) $menu($userRoot,$title,$node,'',$sort--,'layui-icon layui-icon-user');
    $team->rows("UPDATE system_menu SET sort=90 WHERE pid=? AND node='fizzpayadmin/index/index'", [$operationsRoot]);
    $workbench = ['fizzpayadmin/index/index',Security::NODE];
    $roles = [
        '平台所有者'=>[...array_keys($tradeOperationsMenus+$configurationMenus+$userMenus),Merchant::NODE,OpsMerchantUser::NODE,'fizzpayadmin/treasury/withdraw','fizzpayadmin/ledger/index',OpsMarketRate::NODE,Cases::RECORD,Merchant::RECOVERY,Merchant::FEES],
        '商户运营'=>[Merchant::NODE,OpsMerchantUser::NODE,'fizzpayadmin/treasury/withdraw','fizzpayadmin/trade/payin','fizzpayadmin/trade/refunds','fizzpayadmin/trade/payout','fizzpayadmin/cases/dispute','fizzpayadmin/ledger/index'],
        '渠道运营'=>array_keys($configurationMenus),
        '财务运营'=>['fizzpayadmin/treasury/withdraw',OpsMarketRate::NODE,'fizzpayadmin/ledger/index'],
        '合规运营'=>['fizzpayadmin/treasury/bank','fizzpayadmin/treasury/withdraw',Merchant::NODE,OpsMerchantUser::NODE],
        '审计员'=>[Audit::NODE],
    ];
    foreach ($roles as $title=>$grants) {
        $existing = $team->one("SELECT id,`desc` FROM system_auth WHERE title=? AND utype='operator'",[$title]);
        if (!$existing) {
            $team->rows("INSERT INTO system_auth(title,utype,`desc`,status) VALUES(?,'operator','FizzPay 平台角色',1)",[$title]);
            $role = (int) $team->db->lastInsertId();
        } else {
            $role = (int) $existing['id'];
        }
        foreach (array_unique([...$workbench,...$grants]) as $node) {
            if (!$team->one('SELECT auth FROM system_auth_node WHERE auth=? AND node=?',[$role,$node])) {
                $team->rows('INSERT INTO system_auth_node(auth,node) VALUES(?,?)',[$role,$node]);
            }
        }
    }
    $configurationNodes = array_keys($configurationMenus);
    foreach ($team->rows("SELECT DISTINCT auth FROM system_auth_node WHERE node LIKE 'fizzpayadmin/configuration/%'") as $row) {
        $auth = (int) $row['auth'];
        foreach ($configurationNodes as $node) {
            if (!$team->one('SELECT 1 FROM system_auth_node WHERE auth=? AND node=? LIMIT 1', [$auth, $node])) {
                $team->rows('INSERT INTO system_auth_node(auth,node) VALUES(?,?)', [$auth, $node]);
            }
        }
    }
    foreach ($team->rows('SELECT DISTINCT auth FROM system_auth_node WHERE node=?', [Merchant::NODE]) as $row) {
        $auth = (int) $row['auth'];
        if (!$team->one('SELECT 1 FROM system_auth_node WHERE auth=? AND node=? LIMIT 1', [$auth, OpsMerchantUser::NODE])) {
            $team->rows('INSERT INTO system_auth_node(auth,node) VALUES(?,?)', [$auth, OpsMerchantUser::NODE]);
        }
        if (!$team->one('SELECT 1 FROM system_auth_node WHERE auth=? AND node=? LIMIT 1', [$auth, 'fizzpayadmin/treasury/withdraw'])) {
            $team->rows('INSERT INTO system_auth_node(auth,node) VALUES(?,?)', [$auth, 'fizzpayadmin/treasury/withdraw']);
        }
        if (!$team->one('SELECT 1 FROM system_auth_node WHERE auth=? AND node=? LIMIT 1', [$auth, 'fizzpayadmin/ledger/index'])) {
            $team->rows('INSERT INTO system_auth_node(auth,node) VALUES(?,?)', [$auth, 'fizzpayadmin/ledger/index']);
        }
    }
    foreach ($team->rows('SELECT DISTINCT auth FROM system_auth_node WHERE node=?', ['fizzpayadmin/treasury/bank']) as $row) {
        $auth = (int) $row['auth'];
        if (!$team->one('SELECT 1 FROM system_auth_node WHERE auth=? AND node=? LIMIT 1', [$auth, 'fizzpayadmin/treasury/withdraw'])) {
            $team->rows('INSERT INTO system_auth_node(auth,node) VALUES(?,?)', [$auth, 'fizzpayadmin/treasury/withdraw']);
        }
        if (!$team->one('SELECT 1 FROM system_auth_node WHERE auth=? AND node=? LIMIT 1', [$auth, 'fizzpayadmin/ledger/index'])) {
            $team->rows('INSERT INTO system_auth_node(auth,node) VALUES(?,?)', [$auth, 'fizzpayadmin/ledger/index']);
        }
    }
    foreach ($team->rows('SELECT DISTINCT auth FROM system_auth_node WHERE node=?', ['fizzpayadmin/configuration/rates']) as $row) {
        $auth = (int) $row['auth'];
        if (!$team->one('SELECT 1 FROM system_auth_node WHERE auth=? AND node=? LIMIT 1', [$auth, OpsMarketRate::NODE])) {
            $team->rows('INSERT INTO system_auth_node(auth,node) VALUES(?,?)', [$auth, OpsMarketRate::NODE]);
        }
    }
});

if ($demo) {
    $team->tx(static function () use ($team): void {
        foreach (['BRL', 'CNY', 'USD'] as $currency) {
            if (!$team->one('SELECT id FROM fizzpay_platform_bank WHERE currency=? LIMIT 1', [$currency])) {
                $team->rows('INSERT INTO fizzpay_platform_bank(currency,bank,holder,bank_code,account_number) VALUES(?,?,?,?,?)', [$currency, "FizzPay 模拟银行 $currency", 'FizzPay Demo Only', 'TESTBANK', "DEMO-$currency-001"]);
            }
        }
        $team->rows("INSERT INTO fizzpay_fx_rate(sell_currency,buy_currency,rate,fee_bps,effective_at) VALUES('BRL','USD',0.18065,80,'2026-01-01 00:00:00') ON DUPLICATE KEY UPDATE id=id");
        $localMethods = [
            ['PAYIN','mock','模拟支付','dev_mock','developer',[],['CNY','USD','BRL'],1],
            ['PAYIN','card','银行卡',PaymentConfiguration::FLOW_HOSTED_CHECKOUT,'card',[],['USD','BRL'],1],
            ['PAYIN','pix','PIX',PaymentConfiguration::FLOW_PAYMENT_INFO,'local',['BR'],['BRL'],1],
            ['PAYIN','boleto','Boleto',PaymentConfiguration::FLOW_HOSTED_CHECKOUT,'local',['BR'],['BRL'],1],
            ['PAYIN','oxxo','OXXO',PaymentConfiguration::FLOW_HOSTED_CHECKOUT,'local',['MX'],['MXN'],1],
            ['PAYIN','crypto','加密货币',PaymentConfiguration::FLOW_PAYMENT_INFO,'crypto',[],['USDT'],0],
            ['PAYOUT','ach','ACH',PaymentConfiguration::FLOW_HOSTED_CHECKOUT,'bank',['US'],['USD'],1],
            ['PAYOUT','sepa','SEPA',PaymentConfiguration::FLOW_HOSTED_CHECKOUT,'bank',[],['EUR'],1],
            ['PAYOUT','swift','SWIFT',PaymentConfiguration::FLOW_HOSTED_CHECKOUT,'bank',[],['USD','EUR'],1],
        ];
        foreach ($localMethods as [$kind,$method,$name,$flow,$group,$countries,$currencies,$active]) {
            $flows = $method === 'crypto'
                ? [PaymentConfiguration::FLOW_HOSTED_CHECKOUT, PaymentConfiguration::FLOW_PAYMENT_INFO]
                : [$flow];
            $team->rows("INSERT INTO fizzpay_payment_method(kind,code,name,flows,default_flow,category,countries,currencies,required_fields,documents,active) VALUES(?,?,?,?,?,?,?,?, '[]','[]',?) ON DUPLICATE KEY UPDATE id=id", [$kind,$method,$name,json_encode($flows),$flow,$group,json_encode($countries),json_encode($currencies),$active]);
        }
        $sets = ['demo-dev'=>'开发测试','bank-payout'=>'银行出款','br-local'=>'巴西本地收款','card'=>'卡收单','mx-local'=>'墨西哥本地收款'];
        foreach ($sets as $code => $label) $team->rows('INSERT INTO fizzpay_plan(code,name) VALUES(?,?) ON DUPLICATE KEY UPDATE id=id', [$code,$label]);
        foreach (['demo-dev'=>['mock'],'bank-payout'=>['ach','sepa','swift'],'br-local'=>['pix','boleto'],'card'=>['card'],'mx-local'=>['oxxo']] as $code => $methods) {
            foreach ($methods as $method) $team->rows('INSERT INTO fizzpay_plan_method(plan_id,method_id) SELECT p.id,m.id FROM fizzpay_plan p,fizzpay_payment_method m WHERE p.code=? AND m.code=? ON DUPLICATE KEY UPDATE method_id=method_id', [$code,$method]);
        }
        foreach (['demo-mock-a'=>3,'demo-mock-b'=>1] as $code => $weight) {
            $team->rows("INSERT INTO fizzpay_channel(code,name,provider,upstream_adapter_id,state,priority,weight,required_fields,documents) VALUES(?,?,'mock',NULL,'ACTIVE',100,?,'[]','[]') ON DUPLICATE KEY UPDATE id=id", [$code,$code,$weight]);
            foreach (['CNY','USD','BRL'] as $currency) $team->rows("INSERT INTO fizzpay_channel_capability(channel_id,method_id,flow,currency) SELECT c.id,m.id,'dev_mock',? FROM fizzpay_channel c,fizzpay_payment_method m WHERE c.code=? AND m.kind='PAYIN' AND m.code='mock' ON DUPLICATE KEY UPDATE minimum=minimum", [$currency,$code]);
        }
        $opening = gmdate('Y-m-d', strtotime('-45 days UTC'));
        $demoBalances = [
            'TEAM-DEMO-1' => [
                'BRL' => ['available' => 44763, 'frozen' => 0, 'receivable' => 0],
                'CNY' => ['available' => 300, 'frozen' => 0, 'receivable' => 0],
                'USD' => ['available' => 1580000, 'frozen' => 0, 'receivable' => 0],
            ],
            'TEAM-DEMO-2' => [
                'BRL' => ['available' => 9000, 'frozen' => 0, 'receivable' => 0],
                'CNY' => ['available' => 25000, 'frozen' => 6200, 'receivable' => 0],
                'USD' => ['available' => 32000, 'frozen' => 0, 'receivable' => 0],
            ],
        ];
        foreach ($demoBalances as $code => $currencies) {
            $shop = $team->one('SELECT id FROM team_shop WHERE code=? FOR UPDATE', [$code]);
            if (!$shop) {
                continue;
            }
            $team->rows("INSERT INTO fizzpay_plan_shop(plan_id,shop_id) SELECT id,? FROM fizzpay_plan WHERE code='demo-dev' ON DUPLICATE KEY UPDATE plan_id=VALUES(plan_id)", [$shop['id']]);
            $team->rows("INSERT INTO fizzpay_checkout_brand(shop_id,display_name,color,locale) VALUES(?,?,'#196e5c','zh-CN') ON DUPLICATE KEY UPDATE shop_id=shop_id",[$shop['id'],$code==='TEAM-DEMO-1' ? 'FizzPay Demo Store' : 'FizzPay Demo Store 2']);
            $team->rows('INSERT INTO fizzpay_shop_legal(shop_id,legal_name,registration,country,evidence) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE shop_id=shop_id', [$shop['id'], $code . ' LLC', $code, 'US', 'DEMO-KYB']);
            if (!$team->one("SELECT id FROM fizzpay_bank_account WHERE shop_id=? AND evidence='DEMO-BANK-1234'", [$shop['id']])) {
                $account = Identity::encrypt(json_encode(['account' => '0000001234', 'bank_code' => '000000000'], JSON_THROW_ON_ERROR));
                $team->rows("INSERT INTO fizzpay_bank_account(shop_id,rail,currency,country,bank,holder,encrypted_account,tail,evidence,status) VALUES(?,'ACH','USD','US','FizzPay 模拟银行',?,?,'1234','DEMO-BANK-1234','APPROVED')", [$shop['id'], $code . ' LLC', $account]);
            }
            foreach ($currencies as $currency => $parts) {
                if ($team->one('SELECT 1 FROM fizzpay_balance WHERE shop_id=? AND currency=?', [$shop['id'], $currency])) {
                    continue;
                }
                $available = (int) ($parts['available'] ?? 0);
                $frozen = (int) ($parts['frozen'] ?? 0);
                $receivable = (int) ($parts['receivable'] ?? 0);
                $team->rows(
                    'INSERT INTO fizzpay_balance(shop_id,currency,coverage_start,available,frozen,rolling,fixed_reserve,receivable) VALUES(?,?,?,?,?,0,0,?)',
                    [$shop['id'], $currency, $opening, $available, $frozen, $receivable],
                );
                foreach (Finance::COMPONENTS as $component => $label) {
                    $minor = (int) ($parts[$component] ?? 0);
                    if ($minor) {
                        $team->rows("INSERT INTO fizzpay_ledger_entry(shop_id,currency,component,reference,event,delta,before_amount,after_amount,created_at) VALUES(?,?,?,'DEMO-OPENING','演示期初余额',?,0,?,?)", [$shop['id'], $currency, $component, $minor, $minor, $opening]);
                    }
                }
            }
            if ($code === 'TEAM-DEMO-1') {
                foreach ([['Demo Store API',1,0],['出款凭证',0,1],['测试收款与付款',1,1]] as [$name,$payin,$payout]) {
                    if (!$team->one('SELECT id FROM fizzpay_credential WHERE shop_id=? AND name=?', [$shop['id'],$name])) {
                        $subs = json_encode(Credentials::defaultWebhookSubscriptions(), JSON_THROW_ON_ERROR);
                        $team->rows('INSERT INTO fizzpay_credential(public_id,shop_id,name,payin,payout,subscriptions) VALUES(?,?,?,?,?,?)', [bin2hex(random_bytes(16)),$shop['id'],$name,$payin,$payout,$subs]);
                    }
                }
                foreach ([['payin', 'DEMO-PAYIN-001', 'DEPLOY-MOCK-001', 'CNY', 100, 100, 'MOCK', 'SUCCEEDED'], ['payout', 'DEMO-PAYOUT-001', 'WD-DEMO-001', 'USD', 1000, 0, 'SWIFT', 'FAILED']] as $order) {
                    $team->rows('INSERT INTO fizzpay_order(shop_id,direction,trade_no,merchant_reference,currency,amount,captured,method,state) VALUES(?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE trade_no=trade_no', [$shop['id'], ...$order]);
                }
                $payin = $team->one("SELECT id,created_at FROM fizzpay_order WHERE shop_id=? AND trade_no='DEMO-PAYIN-001'", [$shop['id']]);
                $payout = $team->one("SELECT id FROM fizzpay_order WHERE shop_id=? AND trade_no='DEMO-PAYOUT-001'", [$shop['id']]);
                $team->rows("INSERT INTO fizzpay_order_detail(order_id,payment_reference,country,channel) VALUES(?,'mock-000000000014','CN','mock') ON DUPLICATE KEY UPDATE order_id=order_id", [$payin['id']]);
                $team->rows("INSERT INTO fizzpay_order_detail(order_id,payment_reference,country,channel,party_name,party_hint) VALUES(?,'mock-payout-001','US','demobank','Demo Recipient','账户尾号 1234') ON DUPLICATE KEY UPDATE order_id=order_id", [$payout['id']]);
                foreach ([[$payin['id'],'CREATED','创建收款',''],[$payin['id'],'ATTEMPT','第 1 次尝试 · mock',''],[$payin['id'],'PAYMENT_CAPTURE','捕获 ¥1.00','手续费 ¥0.00'],[$payout['id'],'FAILED','银行执行失败','模拟执行']] as $event) {
                    $team->rows('INSERT INTO fizzpay_order_event(order_id,event_code,label,note) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE event_code=event_code', $event);
                }
                $team->rows("INSERT INTO fizzpay_channel_attempt(order_id,sequence_no,channel,provider,product,channel_reference,state,evidence) VALUES(?,1,'mock','FizzPay Demo','模拟收款','mock-000000000014','COMPLETED',?) ON DUPLICATE KEY UPDATE sequence_no=sequence_no", [$payin['id'], json_encode(['environment' => 'demo', 'result' => 'captured'], JSON_THROW_ON_ERROR)]);
                $team->rows("INSERT INTO fizzpay_late_payment(order_id,channel_reference,amount,can_refund) VALUES(?,'DEMO-LATE-REFUND',100,1),(?,'DEMO-LATE-MANUAL',100,0) ON DUPLICATE KEY UPDATE id=id", [$payin['id'],$payin['id']]);
                $ledger = $team->rows("SELECT id,reference,delta FROM fizzpay_ledger_entry WHERE shop_id=? AND currency='CNY' AND component='available' FOR UPDATE", [$shop['id']]);
                if (count($ledger) === 1 && $ledger[0]['reference'] === 'DEMO-OPENING' && (int) $ledger[0]['delta'] === 300) {
                    $team->rows('UPDATE fizzpay_ledger_entry SET delta=200,after_amount=200 WHERE id=?', [$ledger[0]['id']]);
                    $team->rows("INSERT INTO fizzpay_ledger_entry(shop_id,currency,component,reference,event,delta,before_amount,after_amount,created_at) VALUES(?,'CNY','available','DEMO-PAYIN-001','PAYMENT_CAPTURE',100,200,300,?)", [$shop['id'], $payin['created_at']]);
                }
            }
        }
    });
    $demo = $team->one("SELECT id FROM team_shop WHERE code='TEAM-DEMO-1'");
    if ($demo) {
        $statements = new Statements($team);
        $yesterday = gmdate('Y-m-d', time() - 86400);
        $statements->generate((int) $demo['id'], 'USD', 'DAILY', $yesterday, $yesterday);
        $statements->generate((int) $demo['id'], 'USD', 'MONTHLY', $yesterday, $yesterday);
    }
}
NodeService::getMethods(true);
echo "已安装 FizzPay 资金表及两端菜单。\n";
