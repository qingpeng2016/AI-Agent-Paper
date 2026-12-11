<?php
$isRegister = ($mode ?? '') === 'register';
$authTitle = $isRegister ? '创建账号' : '欢迎回来';
$authSubtitle = $isRegister ? '注册后即可登录 AI Research Studio（AIRS）。' : '';
$loginMode = (string) ($_POST['login_mode'] ?? 'account');
$regMode = (string) ($_POST['reg_mode'] ?? 'email');
?>
<div class="auth-mode-pills" data-auth-pills data-auth-field-prefix="login">
<button type="button" class="auth-mode-pill<?= $loginMode === 'account' ? ' active' : '' ?>" data-auth-mode="account">账号登录</button>
<button type="button" class="auth-mode-pill<?= $loginMode === 'email' ? ' active' : '' ?>" data-auth-mode="email">邮箱登录</button>
<button type="button" class="auth-mode-pill<?= $loginMode === 'phone' ? ' active' : '' ?>" data-auth-mode="phone">手机登录</button>
</div>

<?php if ($isRegister): ?>
<div class="auth-mode-pills" data-auth-pills data-auth-field-prefix="reg">
<button type="button" class="auth-mode-pill<?= $regMode === 'email' ? ' active' : '' ?>" data-auth-mode="email">邮箱注册</button>
<button type="button" class="auth-mode-pill<?= $regMode === 'phone' ? ' active' : '' ?>" data-auth-mode="phone">手机注册</button>
</div>
<?php endif; ?>

<?php if ($isRegister): ?>
<form method="post" class="auth-form" action="/student/login/register.html">
<input type="hidden" name="reg_mode" value="<?= htmlspecialchars($regMode) ?>">
<label class="auth-field">
<span class="auth-field-label">登录账号</span>
<input name="username" required minlength="4" maxlength="64" autocomplete="username" placeholder="至少 4 位，用于登录">
</label>
<label class="auth-field" data-auth-panel="reg-email"<?= $regMode === 'phone' ? ' hidden' : '' ?>>
<span class="auth-field-label">邮箱</span>
<input name="email" type="email" autocomplete="email" placeholder="you@school.edu"<?= $regMode === 'email' ? ' required' : '' ?>>
</label>
<label class="auth-field" data-auth-panel="reg-phone"<?= $regMode === 'email' ? ' hidden' : '' ?>>
<span class="auth-field-label">手机号</span>
<input name="phone" inputmode="tel" autocomplete="tel" placeholder="11 位手机号"<?= $regMode === 'phone' ? ' required' : '' ?>>
</label>
<label class="auth-field">
<span class="auth-field-label">密码</span>
<input name="password" type="password" required minlength="8" autocomplete="new-password" placeholder="至少 8 位">
</label>
<label class="auth-field">
<span class="auth-field-label">确认密码</span>
<input name="password_confirm" type="password" required minlength="8" autocomplete="new-password" placeholder="再次输入密码">
</label>
<details class="auth-advanced">
<summary>学位与语言（可选，默认可改）</summary>
<div class="auth-advanced-grid">
<label class="auth-field"><span class="auth-field-label">学位阶段</span>
<select name="degree"><option value="undergrad">本科</option><option value="master" selected>硕士</option><option value="phd">博士</option></select></label>
<label class="auth-field"><span class="auth-field-label">专业</span><input name="major" value="计算机"></label>
<label class="auth-field"><span class="auth-field-label">界面语言</span>
<select name="ui_lang"><option value="zh">中文</option><option value="en">English</option></select></label>
<label class="auth-field"><span class="auth-field-label">默认写作语言</span>
<select name="writing_lang"><option value="zh">中文</option><option value="en">English</option></select></label>
</div>
</details>
<button type="submit" class="auth-submit">免费注册</button>
</form>
<p class="auth-foot">已有账号？<a href="/student/login/index.html">直接登录</a></p>
<?php else: ?>
<form method="post" class="auth-form" action="/student/login/index.html">
<input type="hidden" name="login_mode" value="<?= htmlspecialchars($loginMode) ?>">
<label class="auth-field" data-auth-panel="login-account"<?= $loginMode !== 'account' ? ' hidden' : '' ?>>
<span class="auth-field-label">账号</span>
<input name="username" autocomplete="username" autocapitalize="none" placeholder="注册时设置的账号"<?= $loginMode === 'account' ? ' required' : '' ?>>
</label>
<label class="auth-field" data-auth-panel="login-email"<?= $loginMode !== 'email' ? ' hidden' : '' ?>>
<span class="auth-field-label">邮箱</span>
<input name="login" type="email" autocomplete="username" placeholder="you@example.com"<?= $loginMode === 'email' ? ' required' : '' ?>>
</label>
<label class="auth-field" data-auth-panel="login-phone"<?= $loginMode !== 'phone' ? ' hidden' : '' ?>>
<span class="auth-field-label">手机号</span>
<input name="login" inputmode="tel" autocomplete="tel" placeholder="11 位手机号"<?= $loginMode === 'phone' ? ' required' : '' ?>>
</label>
<label class="auth-field">
<span class="auth-field-label">密码</span>
<input name="password" type="password" required minlength="8" autocomplete="current-password" placeholder="请输入密码">
</label>
<button type="submit" class="auth-submit">登录</button>
</form>
<p class="auth-foot auth-foot--stack">
<span>还没有账号？<a href="/student/login/register.html">免费注册</a></span>
<span><a href="/super/login/index.html">超管入口</a></span>
</p>
<?php endif; ?>