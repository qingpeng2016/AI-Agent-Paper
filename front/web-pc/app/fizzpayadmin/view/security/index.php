<?php if ($error): ?><p class="error" role="alert"><?= $escape($error) ?></p><?php endif ?>
<?php if ($notice): ?><p class="notice" role="status"><?= $escape($notice) ?></p><?php endif ?>
<section><h2>登录</h2>
<?php if (!$isOperator): ?><p>此页面用于运营账号。</p>
<?php else: ?><p class="muted">运营后台登录仅需账号和密码。</p>
<?php endif ?>
</section>
