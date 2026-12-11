<?php

declare(strict_types=1);

namespace app\fizzpay\command;

use app\fizzpay\service\Database;
use app\fizzpay\service\Statements;
use app\fizzpay\service\Team;
use DateTimeImmutable;
use DateTimeZone;
use think\console\Command;
use think\console\Input;
use think\console\Output;

final class Settlement extends Command
{
    protected function configure()
    {
        $this->setName('fizzpay:settle')->setDescription('生成 UTC 日账单与月账单');
    }

    protected function execute(Input $input, Output $output)
    {
        $team = new Team(Database::connect());
        $statements = new Statements($team);
        $team->rows('DELETE FROM fizzpay_api_nonce WHERE received_at < UTC_TIMESTAMP() - INTERVAL 1 DAY');
        $utc = new DateTimeZone('UTC');
        $cutoff = new DateTimeImmutable('-2 hours', $utc);
        $previousDay = $cutoff->modify('-1 day')->format('Y-m-d');
        $previousMonth = $cutoff->modify('last day of previous month')->format('Y-m-d');
        $scopes = $team->rows('SELECT shop_id,currency,coverage_start FROM fizzpay_balance WHERE coverage_start<=?', [$previousDay]);
        foreach ($scopes as $row) {
            $shop = (int) $row['shop_id'];
            $currency = $row['currency'];
            $statements->generate($shop, $currency, 'DAILY', $previousDay, $previousDay);
            if ($row['coverage_start'] <= $previousMonth) {
                $statements->generate($shop, $currency, 'MONTHLY', $previousMonth, $previousMonth);
            }
        }
        $output->writeln('已核对 ' . count($scopes) . ' 个商户币种的账单周期。');
        return 0;
    }
}
