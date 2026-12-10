<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$db = \app\fizzpay\service\Database::connect();
$name = $db->query('SELECT DATABASE()')->fetchColumn();
if (($argv[1] ?? '') !== $name) {
    exit("请将项目目标库名作为第一个参数。\n");
}
if (!$db->query("SELECT GET_LOCK('fizzpay-team-install',10)")->fetchColumn()) {
    throw new RuntimeException('已有迁移执行中');
}
$upgradeIdentity = static function (PDO $db): void {
    if (!$db->query("SHOW COLUMNS FROM team_identity LIKE 'password_hash'")->fetch()) {
        $db->exec('ALTER TABLE team_identity ADD COLUMN password_hash VARCHAR(255) NULL AFTER email');
    }
};
if (in_array('--upgrade-identity', $argv, true)) {
    $upgradeIdentity($db);
    echo "团队凭据结构已就绪。\n";
    exit(0);
}
$syncTeamMenus = static function (PDO $db, int $root): void {
    $groupName = '团队';
    $db->prepare("UPDATE system_menu SET title=? WHERE pid=? AND title IN ('团队、角色与身份','团队、角色、身份') AND url='#'")->execute([$groupName, $root]);
    $findGroup = $db->prepare("SELECT id FROM system_menu WHERE pid=? AND title=? AND url='#' FOR UPDATE");
    $findGroup->execute([$root, $groupName]);
    $group = (int) $findGroup->fetchColumn();
    $insert = $db->prepare("INSERT INTO system_menu(pid,title,icon,node,url,params,target,sort,status) VALUES(?,?,?,?,?,?,'_self',?,1)");
    if (!$group) {
        $insert->execute([$root, $groupName, 'layui-icon layui-icon-group', '', '#', '', 30]);
        $group = (int) $db->lastInsertId();
    }
    $find = $db->prepare("SELECT id FROM system_menu WHERE pid IN (?,?) AND node='fizzpay/team/index' AND params=? FOR UPDATE");
    $move = $db->prepare('UPDATE system_menu SET pid=?,title=?,icon=?,sort=? WHERE id=?');
    foreach (['members' => ['团队成员', 'group', 30], 'roles' => ['角色权限', 'auz', 20], 'profile' => ['个人资料', 'user', 10]] as $page => [$title, $icon, $sort]) {
        $params = 'page=' . $page;
        $icon = 'layui-icon layui-icon-' . $icon;
        $find->execute([$root, $group, $params]);
        $id = $find->fetchColumn();
        if ($id) {
            $move->execute([$group, $title, $icon, $sort, $id]);
        } else {
            $insert->execute([$group, $title, $icon, 'fizzpay/team/index', 'fizzpay/team/index', $params, $sort]);
        }
    }
};
$syncOperationsMenu = static function (PDO $db): void {
    $root = (int) $db->query("SELECT id FROM system_menu WHERE pid=0 AND title='运营后台' AND url='#' ORDER BY id LIMIT 1 FOR UPDATE")->fetchColumn();
    if (!$root) {
        $db->exec("INSERT INTO system_menu(pid,title,icon,node,url,params,target,sort,status) VALUES(0,'运营后台','layui-icon layui-icon-console','','#','','_self',9,1)");
        $root = (int) $db->lastInsertId();
    }
    $find = $db->prepare("SELECT id FROM system_menu WHERE pid=? AND node='fizzpayadmin/index/index' LIMIT 1 FOR UPDATE");
    $find->execute([$root]);
    if (!$find->fetchColumn()) {
        $db->prepare("INSERT INTO system_menu(pid,title,icon,node,url,params,target,sort,status) VALUES(?,'运营工作台','layui-icon layui-icon-home','fizzpayadmin/index/index','fizzpayadmin/index/index','','_self',10,1)")->execute([$root]);
    }
};
if (in_array('--upgrade-menus', $argv, true)) {
    $db->beginTransaction();
    $root = (int) $db->query("SELECT id FROM system_menu WHERE pid=0 AND title IN ('商户后台','FizzPay') AND url='#' ORDER BY title='商户后台' DESC,id LIMIT 1 FOR UPDATE")->fetchColumn();
    if (!$root) {
        throw new RuntimeException('未找到商户后台菜单根节点');
    }
    $db->prepare("UPDATE system_menu SET title='商户后台' WHERE id=?")->execute([$root]);
    $syncTeamMenus($db, $root);
    $syncOperationsMenu($db);
    $db->commit();
    echo "商户后台与运营后台菜单已就绪。\n";
    exit(0);
}
$legacyFile = __DIR__ . '/legacy-tables.txt';
$old = is_readable($legacyFile)
    ? file($legacyFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)
    : [];
$old = is_array($old) ? $old : [];
$tables = $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
$legacy = array_values(array_intersect($old, $tables));
foreach (['system_user','system_menu','system_auth_node','system_oplog'] as $table) {
    if (!in_array($table,$tables,true)) throw new RuntimeException("缺少 $table");
}
echo "库 $name 发现旧业务表 ".count($legacy)." 张\n";
if (!in_array('--apply',$argv,true)) exit(0);
// Create new structures first. A partial DDL run can safely be restarted.
foreach (explode(';',file_get_contents(__DIR__.'/schema.sql')) as $statement) {
    if (trim($statement) !== '') $db->exec($statement);
}
$upgradeIdentity($db);
$db->beginTransaction();
$menus = $db->query('SELECT id,pid,title,node,url FROM system_menu FOR UPDATE')->fetchAll();
$remove = [];
do {
    $size=count($remove);
    foreach ($menus as $m) {
        if ((!$m['pid'] && in_array($m['title'],['FizzPay','MojoPay','商户后台'],true)) || isset($remove[$m['pid']]) || str_starts_with($m['node']??'','fizzpay/') || str_starts_with($m['url']??'','fizzpay/')) {
            $remove[$m['id']]=true;
        }
    }
} while (count($remove)>$size);
if ($remove) $db->exec('DELETE FROM system_menu WHERE id IN ('.implode(',',array_map('intval',array_keys($remove))).')');
$db->exec("DELETE FROM system_auth_node WHERE node LIKE 'fizzpay/%'");
$insert = $db->prepare("INSERT INTO system_menu(pid,title,icon,node,url,params,target,sort,status) VALUES(?,?,'layui-icon layui-icon-group',?,?,?,'_self',?,1)");
$insert->execute([0,'商户后台','','#','',10]);
$syncTeamMenus($db, (int) $db->lastInsertId());
$syncOperationsMenu($db);
// Only the existing platform superuser / specifically authorised operators see the launch node.
$auth=$db->query('SELECT id FROM system_auth WHERE id=1 AND status=1')->fetchColumn();
if ($auth) $db->prepare('INSERT INTO system_auth_node(auth,node) VALUES(?,?)')->execute([$auth,'fizzpay/team/index']);
$db->prepare('UPDATE team_role SET permissions=? WHERE is_owner=1')->execute([json_encode(array_keys(\app\fizzpay\service\Team::RIGHTS))]);
$db->commit();
if ($legacy) {
    // Check for dependencies outside the exact reviewed legacy set before its removal.
    $refs=$db->query("SELECT TABLE_SCHEMA,TABLE_NAME,REFERENCED_TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE REFERENCED_TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL")->fetchAll();
    foreach ($refs as $ref) if (in_array($ref['REFERENCED_TABLE_NAME'],$legacy,true) && ($ref['TABLE_SCHEMA']!==$name || !in_array($ref['TABLE_NAME'],$legacy,true))) throw new RuntimeException('旧业务表存在外部引用，请核对');
    $db->exec('SET FOREIGN_KEY_CHECKS=0');
    try { $db->exec('DROP TABLE '.implode(',',array_map(fn($t)=>"`".$t."`",$legacy))); }
    finally { $db->exec('SET FOREIGN_KEY_CHECKS=1'); }
}
echo "团队结构及三个菜单已安装，已删除 ".count($legacy)." 张旧表。\n";
