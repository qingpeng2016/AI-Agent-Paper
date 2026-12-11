<?php

// config/console.php

return [
    'commands' => [
        'fizzpay:settle' => app\fizzpay\command\Settlement::class,
        'fizzpay:analysis-check' => app\fizzpay\command\FinanceAnalysisCheck::class,
        'fizzpay:webhooks' => app\fizzpay\command\DeliverWebhooks::class,
    ],
];
