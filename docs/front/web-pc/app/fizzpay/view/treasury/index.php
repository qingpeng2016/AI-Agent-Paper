<?php
use app\fizzpay\service\Money;

require __DIR__ . '/../status-badge.php';

$amount = static fn (int|string $value, string $code): string => Money::display((int) $value, $code);
$status = ['PENDING' => '待审核', 'CANCELLED' => '已取消', 'APPROVED' => '已通过', 'REJECTED' => '已驳回', 'DISABLED' => '已停用', 'RELEASED' => '已释放', 'PROCESSING' => '处理中', 'SUCCEEDED' => '成功', 'FAILED' => '失败'];
$formScope = static function (array $extra = []) use ($url, $escape): void {
    parse_str(parse_url($url($extra), PHP_URL_QUERY) ?: '', $parameters);
    foreach ($parameters as $name => $value) {
        echo '<input type="hidden" name="' . $escape($name) . '" value="' . $escape($value) . '">';
    }
};
$currencyOptions = static function (string $selected) use ($escape): void {
    foreach (Money::SYMBOLS as $code => $symbol) {
        echo '<option' . ($code === $selected ? ' selected' : '') . '>' . $escape($code) . '</option>';
    }
};
$fiatCurrencyOptions = static function (string $selected) use ($escape): void {
    foreach (Money::FIAT_SYMBOLS as $code => $symbol) {
        echo '<option' . ($code === $selected ? ' selected' : '') . '>' . $escape($code) . '</option>';
    }
};
?>
<?php if ($error): ?><p class="error" role="alert"><?= $escape($error) ?></p><?php endif ?>
<?php if ($notice): ?><p class="notice" role="status"><?= $escape($notice) ?></p><?php endif ?>
<?php if ($page === 'funds'): ?>
    <section class="funds-shell" aria-label="余额充提">
        <nav class="config-tabs funds-shell-tabs" role="tablist" aria-label="余额充提">
            <?php if ($canDeposit): ?><a href="<?= $escape($url(['tab' => 'deposit'])) ?>" role="tab" aria-selected="<?= $fundsTab === 'deposit' ? 'true' : 'false' ?>">余额充值</a><?php endif ?>
            <?php if ($canWithdraw || !empty($canManageBank)): ?><a href="<?= $escape($url(['tab' => 'withdraw'])) ?>" role="tab" aria-selected="<?= $fundsTab === 'withdraw' ? 'true' : 'false' ?>">余额提现</a><?php endif ?>
        </nav>
        <div class="funds-panel" role="tabpanel">
            <?php if ($fundsTab === 'deposit' && $canDeposit): ?>
                <?php require __DIR__ . '/funds-deposit.php'; ?>
            <?php elseif ($fundsTab === 'withdraw' && ($canWithdraw || !empty($canManageBank))): ?>
                <?php require __DIR__ . '/funds-withdraw.php'; ?>
                <?php if (!empty($canManageBank) && !$platform): require __DIR__ . '/bank-accounts.php'; endif ?>
            <?php endif ?>
        </div>
    </section>
<?php endif ?>
