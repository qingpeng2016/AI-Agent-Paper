<?php
use app\fizzpay\service\Money;
use app\fizzpay\service\PaymentConfiguration;

$hidden = static function (string $op) use ($escape, $csrf): void {
    echo '<input type="hidden" name="csrf" value="' . $escape($csrf) . '"><input type="hidden" name="op" value="' . $escape($op) . '">';
};
$options = static function (array $items, string|int $selected = '') use ($escape): void {
    foreach ($items as $key=>$label) echo '<option value="' . $escape($key) . '"' . ((string) $selected === (string) $key ? ' selected':'') . '>' . $escape($label) . '</option>';
};
$countryOptions = PaymentConfiguration::COUNTRIES;
$currencyOptions = Money::currencyLabels(Money::SYMBOLS);
$fiatCurrencyOptions = Money::currencyLabels(Money::FIAT_SYMBOLS);
$cryptoCurrencyOptions = Money::currencyLabels(Money::CRYPTO_SYMBOLS);
$flowOptions = PaymentConfiguration::FLOWS;
$integrationFlowOptions = PaymentConfiguration::integrationFlows();
$flowLabel = static fn (string $code): string => PaymentConfiguration::flowLabel($code);
$methodOptions = [];
foreach ($methods as $m) {
    $methodOptions[$m['id']] = PaymentConfiguration::methodDisplayLabel($m);
}
$value = static fn (string $key, mixed $default=''): string => $escape($post[$key] ?? $record[$key] ?? $default);
$categoryOptions = [];
$categoryNames = [];
foreach ($categories ?? [] as $category) {
    $categoryOptions[$category['code']] = $category['name'];
    $categoryNames[$category['code']] = $category['name'];
}
$defaultCategory = array_key_first($categoryOptions) ?: 'local';
$multiPickChips = static function (
    string $name,
    array $options,
    array $selected,
    ?string $ariaLabel = null,
    ?string $id = null
) use ($escape): void {
    $ariaLabel ??= $name;
    $idAttr = $id !== null && $id !== '' ? ' id="' . $escape($id) . '"' : '';
    echo '<div class="multi-pick-grid"' . $idAttr . ' role="group" aria-label="' . $escape($ariaLabel) . '">';
    foreach ($options as $value => $label) {
        $valueStr = (string) $value;
        $on = in_array($value, $selected, true)
            || in_array($valueStr, $selected, true)
            || (is_numeric($value) && in_array((int) $value, array_map('intval', $selected), true));
        echo '<label class="multi-pick-chip"><input type="checkbox" name="' . $escape($name) . '[]" value="' . $escape($valueStr) . '"' . ($on ? ' checked' : '') . '><span>' . $escape((string) $label) . '</span></label>';
    }
    echo '</div>';
};
?>
<?php if ($error): ?><p class="error" role="alert"><?= $escape($error) ?></p><?php endif ?>
<?php if ($notice && !in_array($saved ?? '', ['fee', 'subscriptions'], true)): ?><p class="notice" role="status"><?= $escape($notice) ?></p><?php endif ?>
