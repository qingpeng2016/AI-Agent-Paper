<?php

declare(strict_types=1);

function esc_status(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function status_tone(string $code): string
{
    return match (strtoupper($code)) {
        'ACTIVE', 'ENABLED', 'SUCCEEDED', 'APPROVED', 'RELEASED', 'BOOKED', 'POSTED', 'FINAL', 'WON', 'RESOLVED', 'ACCEPTED', '1', 'TRUE' => 'tag-state-on',
        'DISABLED', 'FAILED', 'REJECTED', 'INACTIVE', 'CANCELLED', 'CANCELED', 'PAYMENT_FAILED', 'LOST', 'VOIDED', 'REVOKED', 'EXPIRED', '0', 'FALSE' => 'tag-state-off',
        'DRAFT', 'PENDING', 'PROCESSING', 'REVIEW', 'REFUNDING', 'OPEN', 'EVIDENCE', 'PROVISIONAL',
        'REQUIRES_CONFIRMATION', 'REQUIRES_PAYMENT_METHOD', 'REQUIRES_ACTION', 'REQUIRES_CAPTURE' => 'tag-state-draft',
        default => 'tag-state-draft',
    };
}

/** 已是中文文案、无机器码时的标签色调 */
function status_badge_plain_label(string $label): string
{
    $tone = match ($label) {
        '余额连续', '已生成' => 'ACTIVE',
        '覆盖不足', '余额不连续' => 'FAILED',
        '当日进行中' => 'PROCESSING',
        default => 'PENDING',
    };

    return status_badge($label, $tone);
}

function status_badge(string $label, ?string $toneCode = null): string
{
    $class = $toneCode === null ? 'tag-state-on' : status_tone($toneCode);

    return '<span class="tag ' . esc_status($class) . '">' . esc_status($label) . '</span>';
}

function status_badge_bool(bool $on, string $onLabel = '启用', string $offLabel = '停用'): string
{
    return status_badge($on ? $onLabel : $offLabel, $on ? 'ACTIVE' : 'DISABLED');
}

function status_badge_code(string $code, array $labels): string
{
    $label = $labels[$code] ?? $code;

    return status_badge($label, $code);
}