<section class="auth" aria-labelledby="auth-title">
<?php if (($mode ?? '') === 'register'): ?>
<h1 id="auth-title">注册学生账号</h1>
<p class="auth-hint">注册后按超管设置赠送写作额度。密码至少 8 位。</p>
<form method="post">
<label>账号<input name="username" required minlength="4" autocomplete="username"></label>
<label>密码<input name="password" type="password" required minlength="8" autocomplete="new-password"></label>
<label>邮箱<input name="email" type="email" autocomplete="email" placeholder="name@school.edu"></label>
<label>手机号<input name="phone" inputmode="tel" autocomplete="tel" placeholder="邮箱和手机号至少填一个"></label>
<label>学位阶段
<select name="degree">
<option value="undergrad">本科</option>
<option value="master" selected>硕士</option>
<option value="phd">博士</option>
</select>
</label>
<label>专业<input name="major" value="计算机"></label>
<label>界面语言
<select name="ui_lang"><option value="zh">中文</option><option value="en">English</option></select>
</label>
<label>默认写作语言
<select name="writing_lang"><option value="zh">中文</option><option value="en">English</option></select>
</label>
<button type="submit">注册</button>
</form>
<p class="auth-links"><a href="/student/login/index.html">已有账号，去登录</a></p>
<?php else: ?>
<h1 id="auth-title">学生登录</h1>
<p class="auth-hint">只使用已入库文献写作。没有数据，不会编造结果数字。</p>
<form method="post">
<label>账号<input name="username" required minlength="4" autocomplete="username" autocapitalize="none"></label>
<label>密码<input name="password" type="password" required minlength="8" autocomplete="current-password"></label>
<button type="submit">登录</button>
</form>
<p class="auth-links"><a href="/student/login/register.html">注册新账号</a><a href="/super/login/index.html">超管入口</a></p>
<?php endif; ?>
</section>
