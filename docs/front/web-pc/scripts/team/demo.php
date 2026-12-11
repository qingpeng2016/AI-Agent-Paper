<?php
declare(strict_types=1);
use app\fizzpay\service\Database;
use app\fizzpay\service\Identity;
use app\fizzpay\service\Team;
require dirname(__DIR__,2).'/vendor/autoload.php';
$team=new Team(Database::connect());
$name=$team->db->query('SELECT DATABASE()')->fetchColumn();
if (($argv[1]??'')!==$name || empty($argv[2])) exit("用法：php demo.php 目标库名 本地凭据文件路径\n");
umask(0077);
$accounts=['owner-a@fizzpay.example.test'=>bin2hex(random_bytes(16)),'owner-b@fizzpay.example.test'=>bin2hex(random_bytes(16))];
$f=fopen($argv[2],'x');if (!$f) throw new RuntimeException('凭据文件必须是新文件');
try {
    $team->tx(function()use($team,$accounts,$f){
        $identity=new Identity($team);
        $n = 0;
        foreach($accounts as $email=>$password){
            $uid = $identity->register($email, $password);
            ++$n;
            $team->createShop('Demo Store ' . $n, 'TEAM-DEMO-' . $n, $uid);
            if(fwrite($f,$email." ".$password.PHP_EOL)===false)throw new RuntimeException('凭据写入失败');
        }
        fflush($f);
    });
} catch(Throwable $e){fclose($f);unlink($argv[2]);throw $e;}
fclose($f);
echo "已建两个测试商户，各有独立的 Owner 账号。凭据文件：".$argv[2].PHP_EOL;
