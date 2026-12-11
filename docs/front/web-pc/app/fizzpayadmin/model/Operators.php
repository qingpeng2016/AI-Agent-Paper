<?php

declare(strict_types=1);

namespace app\fizzpayadmin\model;

use app\fizzpay\service\Team;

final class Operators
{
    public function __construct(private Team $team) {}

    public function roles(): array
    {
        return $this->team->rows("SELECT id,title FROM system_auth WHERE utype='operator' AND status=1 ORDER BY sort DESC,id");
    }

    public function listing(): array
    {
        return $this->team->rows("SELECT id,username,nickname,authorize,status,login_at FROM system_user WHERE usertype='operator' AND is_deleted=0 ORDER BY id");
    }

    public function invitations(): array
    {
        return $this->team->rows('SELECT id,username,nickname,email,state,expires_at FROM fizzpay_operator_invite ORDER BY id DESC LIMIT 100');
    }

    public function invite(int $actor, array $data): string
    {
        $username = strtolower(trim((string) ($data['username'] ?? '')));
        $nickname = trim((string) ($data['nickname'] ?? ''));
        $email = Team::email((string) ($data['email'] ?? ''));
        $role = (int) ($data['role'] ?? 0);
        Team::check((bool) preg_match('/^[a-z][a-z0-9_-]{3,49}$/D',$username) && $nickname!=='' && mb_strlen($nickname)<=50,'请输入有效运营账号和昵称');
        return $this->team->tx(function () use ($actor,$username,$nickname,$email,$role): string {
            Team::check(!$this->team->one('SELECT id FROM system_user WHERE username=? FOR UPDATE',[$username]),'登录账号已使用');
            $this->role($role);
            $this->team->rows("UPDATE fizzpay_operator_invite SET state='REVOKED' WHERE username=? AND state='PENDING'",[$username]);
            $token = bin2hex(random_bytes(32));
            $this->team->rows('INSERT INTO fizzpay_operator_invite(username,nickname,email,role_id,token_hash,invited_by,expires_at) VALUES(?,?,?,?,?,?,UTC_TIMESTAMP()+INTERVAL 3 DAY)',[$username,$nickname,$email,$role,hash('sha256',$token),$actor]);
            $this->team->audit($actor,0,'邀请运营用户',$username);
            return $token;
        });
    }

    public function invited(string $token): array
    {
        return $this->team->one("SELECT username,nickname,email FROM fizzpay_operator_invite WHERE token_hash=? AND state='PENDING' AND expires_at>UTC_TIMESTAMP()",[hash('sha256',$token)]);
    }

    public function accept(string $token, string $password): void
    {
        Team::check(strlen($password)>=12 && strlen($password)<=32 && !preg_match('/\s/',$password),'运营密码须为 12 至 32 字节，且不含空白');
        $this->team->tx(function () use ($token,$password): void {
            $invite = $this->team->one("SELECT * FROM fizzpay_operator_invite WHERE token_hash=? AND state='PENDING' AND expires_at>UTC_TIMESTAMP() FOR UPDATE",[hash('sha256',$token)]);
            Team::check((bool) $invite,'邀请已失效');
            Team::check(!$this->team->one('SELECT id FROM system_user WHERE username=? FOR UPDATE',[$invite['username']]),'运营账号已使用');
            $this->role((int) $invite['role_id']);
            $this->team->rows("INSERT INTO system_user(username,password,nickname,usertype,authorize,status,is_deleted) VALUES(?,?,?,'operator',?,1,0)",[$invite['username'],md5($password),$invite['nickname'],$invite['role_id']]);
            $user = (int) $this->team->db->lastInsertId();
            $this->team->rows("UPDATE fizzpay_operator_invite SET state='ACCEPTED' WHERE id=?",[$invite['id']]);
            $this->team->audit($user,0,'接受运营邀请',$invite['username']);
        });
    }

    public function update(int $actor, int $target, int $role, bool $active): void
    {
        Team::check($actor!==$target,'请由其他平台管理人员调整你的账号');
        $this->team->tx(function () use ($actor,$target,$role,$active): void {
            $user = $this->team->one("SELECT username FROM system_user WHERE id=? AND usertype='operator' AND is_deleted=0 FOR UPDATE",[$target]);
            Team::check((bool) $user,'未找到运营用户');
            $this->role($role);
            $this->team->rows('UPDATE system_user SET authorize=?,status=? WHERE id=?',[$role,(int) $active,$target]);
            $this->team->audit($actor,0,'更新运营账号',$user['username'].' · 角色 #'.$role.' · '.($active?'启用':'停用'));
        });
    }

    private function role(int $role): void
    {
        Team::check((bool) $this->team->one("SELECT id FROM system_auth WHERE id=? AND utype='operator' AND status=1",[$role]),'请选择有效运营角色');
    }
}
