<?php
declare(strict_types=1);

namespace app\fizzpay\service;

use PDO;
use RuntimeException;
use think\App;
use think\admin\Library;

final class Database
{
    public static function connect(): PDO
    {
        if ($dsn = getenv('TEAM_DB_DSN')) {
            return self::open($dsn, getenv('TEAM_DB_USER') ?: '', getenv('TEAM_DB_PASSWORD') ?: '');
        }
        $root = dirname(__DIR__, 3);
        $app = Library::$sapp ??= new App($root . '/');
        if (!$app->config->has('database.connections')) {
            $app->config->load($root . '/config/database.php', 'database');
        }
        $admin = $app->config->get('database.connections.mysql');
        $biz = $app->config->get('database.connections.db_fizzpay');
        if (!is_array($admin) || !is_array($biz)) {
            throw new RuntimeException('团队模块需要 mysql 和 db_fizzpay 数据库配置');
        }
        foreach (['hostname', 'hostport', 'database'] as $field) {
            if ($admin[$field] !== $biz[$field]) {
                throw new RuntimeException('团队模块需要同库事务，请配置明确的团队数据库连接');
            }
        }
        return self::open("mysql:host={$admin['hostname']};port={$admin['hostport']};dbname={$admin['database']};charset=utf8mb4", $admin['username'], $admin['password']);
    }

    private static function open(string $dsn, string $user, string $password): PDO
    {
        $pdo = new PDO($dsn, $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_TIMEOUT => 6,
        ]);
        $pdo->exec("SET time_zone = '+00:00'");
        return $pdo;
    }
}
