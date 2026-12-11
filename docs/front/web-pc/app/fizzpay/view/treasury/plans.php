<?php use app\fizzpay\service\Money; ?>
<table>
    <thead><tr><th>扣留编号</th><th>来源单号</th><th>规则版本</th><th>本金</th><th>原扣留</th><th>剩余</th><th>到期时间 UTC</th></tr></thead>
    <tbody>
    <?php if (!$plans): ?><tr><td colspan="7" class="muted">暂无扣留记录</td></tr><?php endif ?>
    <?php foreach ($plans as $plan): ?>
        <tr><td>RH-<?= (int) $plan['id'] ?></td><td><?= $escape($plan['source']) ?></td><td>#<?= (int) $plan['rule_id'] ?> · <?= (int) $plan['rolling_bps'] ?> 基点</td><td><?= $escape(Money::display((int) $plan['principal'], $currency)) ?></td><td><?= $escape(Money::display((int) $plan['amount'], $currency)) ?></td><td><?= $escape(Money::display((int) $plan['remaining'], $currency)) ?></td><td><?= $escape($plan['releases_at']) ?></td></tr>
    <?php endforeach ?>
    </tbody>
</table>
