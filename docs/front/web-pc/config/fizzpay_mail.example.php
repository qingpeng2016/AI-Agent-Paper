<?php

declare(strict_types=1);

/**
 * 复制为生产环境变量或启动脚本 export，勿把真实 API Key 提交到 Git。
 *
 * RESEND_API_KEY   Resend 控制台创建的密钥（https://resend.com/api-keys）
 * RESEND_FROM      发件人，测试可用 FizzPay <onboarding@resend.dev>；上线需在 Resend 验证自有域名
 * TEAM_PUBLIC_URL  商户邀请/找回密码链接入口，例如 https://pay.example.com/team.php
 */

return [
    'resend_api_key' => getenv('RESEND_API_KEY') ?: '',
    'resend_from' => getenv('RESEND_FROM') ?: 'FizzPay <onboarding@resend.dev>',
];