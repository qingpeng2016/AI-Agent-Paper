<?php
use app\fizzpay\service\PaymentConfiguration;

/** @var array<string, mixed> $post */
/** @var array<string, mixed> $record */
/** @var callable $escape */
$storedFields = (array) ($storedFields ?? $post['fields'] ?? json_decode($record['required_fields'] ?? '[]', true) ?: []);
$storedDocuments = (array) ($storedDocuments ?? $post['documents'] ?? json_decode($record['documents'] ?? '[]', true) ?: []);
$hint = $payerRequirementsHint ?? '与支付配置的同类项<strong>合并生效</strong>：任一处勾选即视为要求（取并集）。';
foreach (['fields' => ['legend' => '付款人资料', 'choices' => PaymentConfiguration::payerFieldChoices()], 'documents' => ['legend' => '证件类型', 'choices' => PaymentConfiguration::documentTypeChoices()]] as $group => $meta) {
    $stored = $group === 'fields' ? $storedFields : $storedDocuments;
    echo '<fieldset style="width:100%"><legend>' . $escape($meta['legend']) . '</legend>';
    if ($group === 'fields') {
        echo '<p class="muted" style="margin:0 0 8px;width:100%">' . $hint . '</p>';
    }
    foreach ($meta['choices'] as $key => $choiceLabel) {
        $checked = in_array($key, $stored, true) ? ' checked' : '';
        echo '<label style="display:inline-flex;flex-direction:row"><input type="checkbox" name="' . $group . '[]" value="' . $escape((string) $key) . '"' . $checked . '>' . $escape((string) $choiceLabel) . '</label> ';
    }
    echo '</fieldset>';
}