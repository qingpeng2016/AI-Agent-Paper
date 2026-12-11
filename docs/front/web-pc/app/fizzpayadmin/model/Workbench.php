<?php

declare(strict_types=1);

namespace app\fizzpayadmin\model;

use app\fizzpay\service\Team;

class Workbench
{
    public function __construct(private Team $data) {}

    public function summary(): array
    {
        return $this->data->rows(
            "SELECT b.shop_id,s.name,b.currency,b.frozen,MAX(e.created_at) AS changed_at FROM fizzpay_balance b
             JOIN team_shop s ON s.id=b.shop_id JOIN fizzpay_ledger_entry e ON e.shop_id=b.shop_id AND e.currency=b.currency AND e.component='frozen'
             WHERE b.frozen>0 GROUP BY b.shop_id,s.name,b.currency,b.frozen HAVING MAX(e.created_at)<UTC_TIMESTAMP()-INTERVAL 30 MINUTE ORDER BY changed_at"
        );
    }
}
