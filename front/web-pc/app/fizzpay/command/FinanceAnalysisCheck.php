<?php

declare(strict_types=1);

namespace app\fizzpay\command;

use app\fizzpay\service\Database;
use app\fizzpay\service\Finance;
use app\fizzpay\service\Team;
use DateTimeImmutable;
use DateTimeZone;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * 资金分析无独立汇总表，页面查询时按 fizzpay_ledger_entry 即时计算。
 * 本命令用于运维/本地自检：校验账本衔接并打印与页面一致的按日摘要。
 */
final class FinanceAnalysisCheck extends Command
{
    protected function configure(): void
    {
        $this->setName('fizzpay:analysis-check')
            ->setDescription('校验账本连续性并输出资金分析摘要（读 fizzpay_ledger_entry，非单独跑批生成分析表）')
            ->addOption('shop', null, Option::VALUE_OPTIONAL, 'team_shop.id，省略则检查全部有余额的商户币种')
            ->addOption('currency', null, Option::VALUE_OPTIONAL, '币种，如 USDT')
            ->addOption('start', null, Option::VALUE_OPTIONAL, 'UTC 开始日期 YYYY-MM-DD')
            ->addOption('end', null, Option::VALUE_OPTIONAL, 'UTC 结束日期 YYYY-MM-DD')
            ->addOption('component', null, Option::VALUE_OPTIONAL, '余额类别', 'available');
    }

    protected function execute(Input $input, Output $output): int
    {
        $team = new Team(Database::connect());
        $finance = new Finance($team);
        $utc = new DateTimeZone('UTC');
        $today = new DateTimeImmutable('today', $utc);
        $defaultEnd = $today->format('Y-m-d');
        $defaultStart = $today->modify('-1 day')->format('Y-m-d');
        $start = (string) ($input->getOption('start') ?: $defaultStart);
        $end = (string) ($input->getOption('end') ?: $defaultEnd);
        $component = (string) ($input->getOption('component') ?: 'available');
        $shopFilter = $input->getOption('shop');
        $currencyFilter = $input->getOption('currency');

        $scopes = $team->rows('SELECT shop_id, currency, coverage_start FROM fizzpay_balance ORDER BY shop_id, currency');
        $failures = 0;
        foreach ($scopes as $row) {
            $shop = (int) $row['shop_id'];
            $currency = (string) $row['currency'];
            if ($shopFilter !== null && $shop !== (int) $shopFilter) {
                continue;
            }
            if (is_string($currencyFilter) && $currencyFilter !== '' && strcasecmp($currency, $currencyFilter) !== 0) {
                continue;
            }
            try {
                $result = $finance->analysis($shop, $currency, $component, $start, $end);
            } catch (\Throwable $e) {
                ++$failures;
                $output->writeln("<error>shop={$shop} {$currency}: {$e->getMessage()}</error>");
                continue;
            }
            $badDays = array_filter($result['days'], static fn (array $d): bool => in_array($d['state'], ['覆盖不足', '余额不连续'], true));
            $label = "shop={$shop} {$currency} {$start}..{$end} coverage={$result['coverage']}";
            if ($badDays !== []) {
                ++$failures;
                $output->writeln("<comment>{$label} · 异常日 " . count($badDays) . '</comment>');
                foreach ($badDays as $day => $item) {
                    $output->writeln("  {$day} {$item['state']} entries=" . count($item['entries']));
                }
                continue;
            }
            if ($result['summary'] === []) {
                $output->writeln("<comment>{$label} · 无汇总（区间含当日进行中或部分日未终态）</comment>");
            } else {
                $s = $result['summary'];
                $prov = !empty($result['summaryProvisional']) ? ' provisional' : '';
                $output->writeln("{$label}{$prov} · open={$s['opening']} +{$s['increase']} -{$s['decrease']} close={$s['closing']}");
            }
        }
        if ($failures > 0) {
            $output->writeln("<error>完成：{$failures} 项需关注</error>");
            return 1;
        }
        $output->writeln('<info>资金分析自检通过</info>');
        return 0;
    }
}