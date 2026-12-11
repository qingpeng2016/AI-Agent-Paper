<?php

declare(strict_types=1);

namespace app\fizzpayadmin\controller;

use app\fizzpay\service\Database;
use app\fizzpay\service\Team;

class Audit extends Page
{
    public const NODE = 'fizzpayadmin/audit/index';

    /**
     * 运营审计日志
     * @auth true
     * @menu true
     */
    public function index()
    {
        $this->requireNode(self::NODE);
        $title='审计日志';
        if ($this->request->get('panel') !== '1') return $this->panel($title,self::NODE);
        $team=new Team(Database::connect());
        $filters=$this->request->only(['actor','action','reference','start','end'],'get');
        $conditions=["(node LIKE 'fizzpay/%' OR node LIKE 'fizzpayadmin/%')"];
        $params=[];
        foreach (['actor'=>'username','action'=>'action','reference'=>'content'] as $key=>$field) {
            if (!empty($filters[$key])) { $conditions[]="$field LIKE ?"; $params[]='%'.addcslashes(trim((string) $filters[$key]),'%_\\').'%'; }
        }
        foreach (['start'=>'>=','end'=>'<='] as $key=>$operator) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/D',(string) ($filters[$key] ?? ''))) { $conditions[]="DATE(create_at)$operator?"; $params[]=$filters[$key]; }
        }
        $rows=$team->rows('SELECT username,action,node,content,create_at FROM system_oplog WHERE '.implode(' AND ',$conditions).' ORDER BY id DESC LIMIT 200',$params);
        return $this->render('audit/index',compact('title','filters','rows'));
    }
}
