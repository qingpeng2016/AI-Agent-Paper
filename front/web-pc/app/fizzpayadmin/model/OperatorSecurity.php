<?php

declare(strict_types=1);

namespace app\fizzpayadmin\model;

use app\fizzpay\service\Identity;
use app\fizzpay\service\Team;

final class OperatorSecurity
{
    public function __construct(private Team $team) {}

    public function checkPassword(int $user, string $password): void
    {
        (new Identity($this->team))->throttle('operator-password:'.$user);
        $row=$this->team->one("SELECT password FROM system_user WHERE id=? AND usertype='operator' AND status=1 AND is_deleted=0",[$user]);
        Team::check($row && hash_equals($row['password'],md5($password)),'运营账号或密码无效');
    }
}
