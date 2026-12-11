<?php

declare(strict_types=1);

namespace app\fizzpay\command;

use app\fizzpay\service\Database;
use app\fizzpay\service\Team;
use app\fizzpay\service\WebhookDelivery;
use think\console\Command;
use think\console\Input;
use think\console\Output;

final class DeliverWebhooks extends Command
{
    protected function configure()
    {
        $this->setName('fizzpay:webhooks')->setDescription('按计划投递待发送的 Webhook');
    }

    protected function execute(Input $input, Output $output)
    {
        $team = new Team(Database::connect());
        $isTest = getenv('APP_ENV') === 'test';
        if ($isTest && !str_starts_with($team->db->getAttribute(\PDO::ATTR_CONNECTION_STATUS), '127.0.0.1')) {
            throw new \RuntimeException('联调投递需要本机数据库');
        }
        $processed = (new WebhookDelivery($team, $isTest))->process();
        $output->writeln('已处理 ' . $processed . ' 次投递。');
        return 0;
    }
}
