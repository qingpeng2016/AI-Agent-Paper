<?php
use app\fizzpay\service\Team;

require __DIR__ . '/../status-badge.php';

$labels=['login'=>'商户登录','forgot'=>'找回密码','accept'=>'接受商户邀请','reset'=>'重置密码','members'=>'团队成员','roles'=>'商户角色','profile'=>'个人资料','security'=>'修改密码'];
$platform = $platform ?? false;
$embedded = $embedded ?? false;
$authPage = in_array($page, ['login', 'accept', 'forgot', 'reset'], true);
function esc(mixed $value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
$form = static function (string $op, string $content, string $class = '') use ($sid, $csrf, $embedded): string {
    $target = $embedded && in_array($op, ['login', 'transfer'], true) ? ' target="_top"' : '';
    $attrs = $class !== '' ? ' class="'.esc($class).'"' : '';
    return '<form method="post"'.$attrs.$target.'><input type="hidden" name="csrf" value="'.esc($csrf).'"><input type="hidden" name="shop" value="'.(int)$sid.'"><input type="hidden" name="op" value="'.esc($op).'">'.$content.'</form>';
};
function feedback(string $notice, string $error): void {
    if ($notice !== '') echo '<p class="notice" role="status">' . esc($notice) . '</p>';
    if ($error !== '') echo '<p class="error" role="alert">' . esc($error) . '</p>';
}
function field(string $label,string $name,string $type='text',bool $required=true,string $value=''):string {
    return '<label>'.esc($label).'<input type="'.esc($type).'" name="'.esc($name).'" value="'.esc($value).'"'.($required?' required':'').'></label>';
}
function options(array $items,$selected=null):string {
    $html='';foreach($items as $id=>$name)$html.='<option value="'.esc($id).'"'.((string)$id===(string)$selected?' selected':'').'>'.esc($name).'</option>';return $html;
}
function selectBox(string $label,string $name,array $items,$selected=null,?string $placeholder=null):string {
    $empty = $placeholder === null ? '' : '<option value="" disabled'.(isset($items[$selected])?'':' selected').'>'.esc($placeholder).'</option>';
    return '<label><span class="control-label">'.esc($label).'</span><span class="team-select"><select name="'.esc($name).'" required>'.$empty.options($items,$selected).'</select></span></label>';
}
function hidden(string $name,$value):string{return '<input type="hidden" name="'.esc($name).'" value="'.esc($value).'">';}
function masked(string $email):string {[$local,$domain]=explode('@',$email,2);return mb_substr($local,0,1).'***@'.$domain;}
function rightsForm(array $all,array $allowed,array $on):string {
    $s='<div class="checks">';
    foreach($all as $k=>$v)$s.='<label><input type="checkbox" name="rights[]" value="'.esc($k).'"'.(in_array($k,$allowed,true)?'':' disabled').(in_array($k,$on,true)?' checked':'').'>'.esc($v).'<small>'.esc(Team::NODE_NAMES[$k]).'</small></label>';
    return $s.'</div>';
}
$can=fn(string $p)=>in_array($p,$ctx['rights']??[],true);
$canEditRole = $can('roles') && (!$platform || $canManage);
$roles=$ctx?$team->rows('SELECT * FROM team_role WHERE shop_id=? ORDER BY is_owner DESC,id',[$sid]):[];
$assignable=[];
foreach($roles as $r)if(!$r['is_owner'] && !array_diff(json_decode($r['permissions'],true),$ctx['rights']))$assignable[$r['id']]=$r['name'];
$roleDraft = $_POST['role'] ?? '0';
$roleDraftId = is_string($roleDraft) && ctype_digit($roleDraft) ? (int) $roleDraft : null;
$reopenRole = $page === 'roles' && $canEditRole && $error !== '' && ($_POST['op'] ?? '') === 'save_role'
    && ($roleDraftId === 0 || isset($assignable[$roleDraftId]));
$reopenPassword = $page === 'security' && $error !== '' && is_string($_POST['op'] ?? null) && $_POST['op'] === 'password';
$reopenTransfer = $page === 'members' && $error !== '' && (($_POST['op'] ?? '') === 'transfer' || !empty($reopenTransferFromSession));
$transferTargetDraft = $reopenTransfer && is_string($_POST['target'] ?? null) ? $_POST['target'] : null;
$transferRoleDraft = $reopenTransfer && is_string($_POST['role'] ?? null) ? $_POST['role'] : null;
$nav=[];
if ($user && $ctx && !$platform){
    foreach($team->rows("SELECT title,params FROM system_menu WHERE node='fizzpay/team/index' AND status=1 ORDER BY sort DESC,id") as $row){
        parse_str($row['params'],$params);$k=$params['page']??'';
        if (Team::canViewPage($ctx, $k)) $nav[$k]=$row['title'];
    }
}
$shopPicker = $platform && $user && $shops ? $form('switch',
    selectBox('当前商户', 'target', array_column($shops, 'name', 'id'), $sid, '选择商户').
    '<button class="button-secondary">切换</button>'
) : '';
?><!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=esc($labels[$page])?> · FizzPay</title><link rel="stylesheet" href="/static/team.css?v=workspace-ui-23"></head><body<?= $authPage ? ' class="auth-page"' : ($platform || $embedded ? ' class="platform-team"' : '') ?>>
<?php if (!$platform && !$embedded): ?>
    <header class="team-header">
        <b>FizzPay</b><span class="team-header-path">商户后台</span>
        <?php if ($user): ?><div class="team-header-actions"><?=$form('logout', '<button class="button-secondary">退出</button>')?></div><?php endif; ?>
    </header>
<?php endif; ?>
<div class="layout<?= $authPage ? ' auth-layout' : ' team-workspace' ?>">
    <?php if ($user && !$authPage && !$platform && !$embedded): ?>
        <nav aria-label="商户后台导航"><details class="team-nav-group" open><summary>团队</summary>
            <?php foreach ($nav+['profile'=>'个人资料'] as $k=>$title): ?>
                <a<?=$page===$k ? ' class="current" aria-current="page"' : ''?> href="?p=<?=$k?>"><?=esc($title)?></a>
            <?php endforeach; ?>
        </details></nav>
    <?php endif; ?>
    <main>
<?php
if (!$authPage) {
    echo '<div class="page-toolbar"><h1>' . esc($labels[$page]) . '</h1>';
    if ($shopPicker) echo '<div class="shop-picker">'.$shopPicker.'</div>';
    elseif (!$platform && $ctx) echo '<span class="muted">当前商户 · '.esc($ctx['shop']).'</span>';
    echo '</div>';
    feedback($notice, ($reopenRole || $reopenPassword || $reopenTransfer) ? '' : $error);
}
$pass=field('密码','password','password');
if($authPage){
    echo '<section class="auth" aria-labelledby="auth-title"><h1 id="auth-title">' . esc($labels[$page]) . '</h1>';
    feedback($notice, $error);
    if ($page === 'login') {
        $email = is_string($_POST['email'] ?? null) ? esc($_POST['email']) : '';
        echo $form('login',
            '<label>登录账号<input type="text" name="email" data-login-account placeholder="商户邮箱" autocomplete="section-merchant username" autocapitalize="none" spellcheck="false" value="'.$email.'" required></label>'.
            '<label>密码<input type="password" name="password" autocomplete="section-merchant current-password" required></label>'.
            '<button type="submit">登录</button>'
        );
        echo '<div class="auth-links" style="justify-content:flex-end"><a href="?p=forgot">忘记密码</a></div>';
    }
    elseif ($page === 'forgot') {
        if (!empty($recoveryLink)) {
            echo '<div class="secret-callout" style="margin:0 0 16px;text-align:left">';
            echo '<p class="muted" style="margin:0 0 8px">邮件未能投递时，请直接使用下方重置链接（120 分钟内有效，请勿转发）：</p>';
            echo '<p style="margin:0 0 10px"><a class="button-secondary" href="' . esc($recoveryLink) . '">打开重置密码页</a></p>';
            echo '<code style="word-break:break-all;display:block">' . esc($recoveryLink) . '</code>';
            echo '</div>';
        }
        $forgotEmail = is_string($_POST['email'] ?? null) ? esc($_POST['email']) : '';
        echo $form('forgot', field('登录邮箱', 'email', 'email', true, $forgotEmail) . '<button>发送重置邮件</button>');
    }
    else {
        $token=$_GET['token']??$_POST['token']??'';
        if($page==='accept' && isset($team)){
            $invite=$team->one("SELECT i.email,s.name shop,r.name role FROM team_invite i JOIN team_shop s ON s.id=i.shop_id JOIN team_role r ON r.id=i.role_id WHERE i.token_hash=? AND i.status='PENDING' AND i.expires_at>UTC_TIMESTAMP()", [hash('sha256',$token)]);
            if($invite)echo '<p>'.esc($invite['shop']).' · '.esc($invite['role']).' · '.esc(masked($invite['email'])).'</p><p>已有账号输入当前密码，新用户设置至少 10 字节的密码。</p>';
        }
        echo $form($page,hidden('token',$token).$pass.'<button>'.esc($labels[$page]).'</button>');
    }
    if ($page !== 'login') echo '<div class="auth-links"><a href="?p=login">返回商户登录</a></div>';
    echo '</section>';
} elseif ($platform && $page === 'profile') {
    echo '<div class="cards"><section><h2>系统登录账号</h2><dl><dt>账号</dt><dd>'.esc($user['username']).'</dd><dt>昵称</dt><dd>'.esc($user['nickname'] ?: '—').'</dd><dt>联系邮箱</dt><dd>'.esc($user['contact_mail'] ?: '—').'</dd></dl><p class="muted">可通过右上角「基本资料」和「安全设置」修改系统账号资料与密码。</p></section>'.
        '<section><h2>当前商户</h2><p>'.esc($ctx['shop'] ?? '暂无商户').'</p><p>'.esc($ctx['shop_code'] ?? '—').'</p><p class="muted">'.($canManage ? '平台管理权限' : '平台只读权限').'</p></section></div>';
} elseif ($platform && !$ctx) {
    echo '<section><p class="empty-state">暂无可管理的商户。</p></section>';
} elseif($page==='profile'){
    $securityUrl = '?p=security'.($embedded ? '&amp;embed=1' : '');
    echo '<div class="cards profile-cards">';
    echo '<section class="profile-card"><h2>登录账号</h2>';
    echo '<div class="profile-email">'.esc($user['email']).'</div>';
    echo '<div class="profile-badges">'.status_badge('邮箱已验证', 'ACTIVE').'</div>';
    echo '<p class="muted">密码在单独页面维护，避免误操作。</p>';
    echo '<a class="button-secondary profile-action" href="'.$securityUrl.'">修改密码</a></section>';
    echo '<section class="profile-card"><h2>所属商户</h2><div class="meta-grid profile-meta">';
    echo '<div><div class="meta-label">当前商户</div><div>'.esc($ctx['shop']).'</div></div>';
    echo '<div><div class="meta-label">商户号</div><div><code class="inline-code">'.esc($ctx['shop_code']).'</code></div></div>';
    echo '<div><div class="meta-label">账户角色</div><div>'.esc($ctx['name']).(!empty($ctx['is_owner']) ? ' <span class="tag">Owner</span>' : '').'</div></div>';
    echo '<div><div class="meta-label">权限范围</div><div>'.count($ctx['rights']).' 项功能权限</div></div>';
    echo '</div></section></div>';
} elseif($page==='security') {
    $profileUrl = '?p=profile'.($embedded ? '&amp;embed=1' : '');
    $securityDialogs = '<dialog id="password-change" aria-labelledby="password-change-title"'.($reopenPassword ? ' data-reopen' : '').'>';
    $securityDialogs .= '<div class="section-heading"><h2 id="password-change-title">修改密码</h2><button type="button" class="button-secondary" aria-label="关闭" data-close>×</button></div>';
    if ($reopenPassword) {
        $securityDialogs .= '<p class="error" role="alert">'.esc($error).'</p>';
    }
    $securityDialogs .= '<p class="muted">须填写当前密码与新密码。</p>';
    $securityDialogs .= $form('password', $pass.field('新密码','new_password','password').'<div class="dialog-actions"><button type="button" class="button-secondary" data-close>取消</button><button type="submit">保存密码</button></div>', 'stack-form');
    $securityDialogs .= '</dialog>';
    echo '<p class="detail-back"><a href="'.$profileUrl.'">← 返回个人资料</a></p>';
    echo '<div class="security-stack">';
    echo '<section class="stack-panel"><h2>修改密码</h2><p class="muted">在此修改不会发送邮件，须已知当前密码。忘记密码请到登录页使用<a href="?p=forgot">找回密码</a>（将发送重置邮件）。保存后请使用新密码重新登录。</p>';
    echo '<button type="button" class="button-secondary security-action-trigger" data-open="password-change">修改密码</button></section>';
    echo '</div>';
    echo $securityDialogs;
} elseif ($page === 'roles' && $can('roles')) {
    echo '<section><div class="section-heading"><h2>当前角色</h2>'.
        ($canEditRole ? '<button type="button" data-open="role-new">新建角色</button>' : '').'</div><ul class="role-list">';
    $dialogs = '';
    foreach (array_merge($roles, [['id'=>0, 'is_owner'=>0, 'name'=>'', 'permissions'=>'[]']]) as $r) {
        $id = (int) $r['id'];
        $key = $id ? 'role-'.$id : 'role-new';
        $savedRights = json_decode($r['permissions'], true);
        $editable = $canEditRole && (!$id || isset($assignable[$id]));
        if ($id) {
            echo '<li><div><strong>'.esc($r['name']).'</strong>';
            if ($r['is_owner']) echo ' <span class="tag">内建</span>';
            echo '<div class="muted">'.count($savedRights).' 项权限</div></div>';
            if ($editable) {
                echo '<div class="row-actions"><button type="button" class="button-secondary" data-open="'.$key.'">编辑</button>'.
                    $form('delete_role', hidden('role', $id).'<button class="button-danger" data-confirm="确认删除此角色？">删除</button>').'</div>';
            }
            echo '</li>';
        }
        if (!$editable) continue;
        $reopen = $reopenRole && $roleDraftId === $id;
        $name = $reopen && is_string($_POST['name'] ?? null) ? $_POST['name'] : $r['name'];
        $checked = $reopen ? array_filter((array) ($_POST['rights'] ?? []), 'is_string') : $savedRights;
        $dialogTitle = $id ? '编辑角色' : '新建角色';
        $draftError = $reopen ? '<p class="error" role="alert">'.esc($error).'</p>' : '';
        $dialogs .= '<dialog id="'.$key.'" aria-labelledby="'.$key.'-title"'.($reopen ? ' data-reopen' : '').'>'.
            '<div class="section-heading"><h2 id="'.$key.'-title">'.$dialogTitle.'</h2><button type="button" class="button-secondary" aria-label="关闭" data-close>×</button></div>'.
            '<p class="muted">只能勾选本人已有的权限，使用中的角色不能撤销权限。</p>'.$draftError.
            $form('save_role', hidden('role', $id).field('角色名称','name','text',true,$name).
                '<p class="count"></p>'.rightsForm(Team::RIGHTS,$ctx['rights'],$checked).
                '<div class="dialog-actions"><button class="button-secondary" type="button" data-close>取消</button><button>'.
                ($id?'保存修改':'创建角色').'</button></div>').'</dialog>';
    }
    echo '</ul></section>'.$dialogs;
} elseif($page==='members' && ($platform || isset($nav['members']))){
    if ($can('invite')) {
        $inviteDraft = $error !== '' && ($_POST['op'] ?? '') === 'invite';
        $inviteEmail = $inviteDraft && is_string($_POST['email'] ?? null) ? $_POST['email'] : '';
        $inviteRole = $inviteDraft && is_string($_POST['role'] ?? null) ? $_POST['role'] : null;
        echo '<section class="invite-form"><h2>邀请成员</h2>'.
            $form('invite', field('邀请邮箱','email','email',true,$inviteEmail).
                selectBox('拟分配角色','role',$assignable,$inviteRole,'选择角色').
                '<button'.($assignable ? '' : ' disabled').'>发送邀请</button>').
            ($assignable ? '' : '<p class="muted">暂无可以分配的角色。</p>').'</section>';
    }
    $targets=[];
    if($can('members')||$can('remove')||$can('assign')||$ctx['is_owner']){
        $list=$team->rows('SELECT m.*,r.name,r.is_owner,i.email,(u.status=1 AND u.is_deleted=0) AS transfer_ready FROM team_member m JOIN team_identity i ON i.user_id=m.user_id JOIN team_role r ON r.id=m.role_id JOIN system_user u ON u.id=m.user_id WHERE m.shop_id=? ORDER BY m.active DESC,r.is_owner DESC,i.email',[$sid]);
        foreach ($list as $m) {
            $t = (int) $m['user_id'];
            if ($m['active'] && !$m['is_owner'] && $uid !== $t && isset($assignable[$m['role_id']]) && $ctx['is_owner'] && $m['transfer_ready']) {
                $targets[$t] = masked($m['email']);
            }
        }
        echo '<section><div class="section-heading"><h2>成员</h2>';
        if ($ctx['is_owner']) {
            echo '<button type="button" class="button-secondary" data-open="transfer-owner-dialog">转移 Owner</button>';
        }
        echo '</div><table class="team-table"><thead><tr><th>成员</th><th>状态</th><th>角色</th><th class="col-actions">操作</th></tr></thead><tbody>';
        foreach($list as $m){$t=(int)$m['user_id'];echo '<tr><td>'.esc(masked($m['email'])).'</td><td>'.($m['active']?status_badge('有效','ACTIVE'):status_badge('已移除','DISABLED')).'</td><td>'.esc($m['name']).'</td><td class="col-actions"><div class="table-actions">';
            if($m['active']&&!$m['is_owner']&&$uid!==$t && isset($assignable[$m['role_id']])){
                if($can('assign'))echo $form('assign',hidden('target',$t).selectBox('角色','role',$assignable,$m['role_id']).'<button class="button-secondary">改派</button>');
                if($can('remove'))echo $form('remove',hidden('target',$t).'<button class="button-danger" data-confirm="移除该店成员？">移除</button>');
            }echo '</div></td></tr>';
        }echo '</tbody></table></section>';
        if ($ctx['is_owner']) {
            echo '<dialog id="transfer-owner-dialog" class="dialog-wide" aria-labelledby="transfer-owner-dialog-title"'.($reopenTransfer ? ' data-reopen' : '').'>';
            echo '<div class="section-heading"><h2 id="transfer-owner-dialog-title" style="margin:0">转移 Owner</h2><button type="button" class="button-secondary" data-close aria-label="关闭">×</button></div>';
            echo '<p class="muted" style="margin:0 0 14px">目标成员须为 ACTIVE。转移后，你将使用选定的角色。</p>';
            if ($reopenTransfer && $error !== '') {
                echo '<p class="error" role="alert" style="margin:0 0 14px">'.esc($error).'</p>';
            }
            if ($targets && $assignable) {
                echo $form('transfer',
                    selectBox('目标 ACTIVE 成员', 'target', $targets, $transferTargetDraft, '选择目标成员').
                    selectBox('转移后我的角色', 'role', $assignable, $transferRoleDraft, '选择自定义角色').
                    '<div class="dialog-actions"><button type="button" class="button-secondary" data-close>取消</button><button data-confirm="确认转移本店所有权？">确认转移</button></div>',
                    'stack-form'
                );
            } else {
                echo '<p class="empty-state">'.($targets ? '暂无可以分配给原 Owner 的角色。' : '暂无符合条件的成员。').'</p>';
                echo '<div class="dialog-actions"><button type="button" class="button-secondary" data-close>关闭</button></div>';
            }
            echo '</dialog>';
        }
    }
    if($can('invite') || $platform){
        echo '<section><h2>成员邀请</h2><table class="team-table"><thead><tr><th>邀请邮箱</th><th>角色</th><th>投递</th><th>状态</th><th>有效期 UTC</th><th class="col-actions">操作</th></tr></thead><tbody>';
        $inviteStatusLabels = ['PENDING' => '待接受', 'EXPIRED' => '已过期', 'ACCEPTED' => '已接受', 'REVOKED' => '已撤销'];
        $invites = $team->rows("SELECT i.*,r.name,IF(i.status='PENDING' AND i.expires_at<=UTC_TIMESTAMP(),'EXPIRED',i.status) display_status FROM team_invite i LEFT JOIN team_role r ON r.id=i.role_id WHERE i.shop_id=? ORDER BY i.id DESC",[$sid]);
        if (!$invites) echo '<tr><td colspan="6" class="empty-state">暂无邀请记录</td></tr>';
        foreach($invites as $inv){
            echo '<tr><td>'.esc(masked($inv['email'])).'</td><td>'.esc($inv['name']??'已删除').'</td><td>'.esc($inv['delivery']).'</td><td>'.status_badge_code((string) $inv['display_status'], $inviteStatusLabels).'</td><td>'.esc($inv['expires_at']).'</td><td class="col-actions"><div class="table-actions">';
            if($can('invite') && in_array($inv['display_status'],['EXPIRED','PENDING'],true) && isset($assignable[$inv['role_id']]))echo $form('invite',hidden('email',$inv['email']).hidden('role',$inv['role_id']).'<button class="button-secondary">重发</button>');
            if($can('invite') && $inv['display_status']==='PENDING' && isset($assignable[$inv['role_id']]))echo $form('revoke',hidden('target',$inv['id']).'<button class="button-danger" data-confirm="撤销此邀请？">撤销</button>');echo '</div></td></tr>';
        }echo '</tbody></table></section>';
    }
} else {http_response_code(403);echo '<section>当前角色无权访问此页面。</section>';}
?></main></div><script src="/static/team.js?v=platform-team"></script></body></html>
