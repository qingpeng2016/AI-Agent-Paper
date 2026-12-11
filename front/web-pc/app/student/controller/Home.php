<?php

declare(strict_types=1);

namespace app\student\controller;

use app\aipaper\controller\Portal;
use app\aipaper\service\Paper;
use app\aipaper\service\PaperException;
use think\facade\Db;

class Home extends Portal
{
    public function index()
    {
        if ((new Paper())->flag('maintenance')) {
            echo '系统维护中';
            exit;
        }
        $this->guard('student');
        $paper = new Paper();
        if ($this->request->isPost()) {
            $act = (string) $this->request->post('act');
            try {
                if ($act === 'lang') {
                    $lang = $this->request->post('ui_lang') === 'en' ? 'en' : 'zh';
                    Db::name('mvp_user_profiles')->where('user_id', $this->uid())->update(['ui_lang' => $lang, 'updated_at' => $paper->now()]);
                    $this->redirect('/student/home/index.html');
                }
                if ($act === 'copy') {
                    $paper->copyManuscript($this->uid(), (int) $this->request->post('id'));
                    $this->redirect('/student/home/index.html');
                }
                if ($act === 'patch') {
                    $paper->patchManuscript($this->uid(), (int) $this->request->post('id'), $this->request->post());
                    $this->redirect('/student/home/index.html');
                }
            } catch (PaperException $e) {
                $this->flashError($e);
            }
        }
        $all = $paper->manuscripts($this->uid());
        $totalRows = count($all);
        $rows = array_slice($all, 0, 50);
        foreach ($rows as &$row) {
            $name = Db::name('mvp_pack_snapshots')->alias('s')
                ->join('mvp_discipline_packs p', 'p.id = s.pack_id')
                ->where('s.id', (int) $row['pack_snapshot_id'])
                ->value('p.name_zh');
            $row['pack_name'] = (string) $name;
            $row['updated_at'] = substr((string) $row['updated_at'], 0, 19);
        }
        unset($row);
        $this->render('student', 'home', [
            'title' => '稿件列表',
            'rows' => $rows,
            'totalRows' => $totalRows,
            'balance' => $paper->balance($this->uid()),
            'packs' => $paper->catalog(),
            'allowWizard' => $paper->flag('allow_wizard'),
        ]);
    }

    public function fresh()
    {
        if ((new Paper())->flag('maintenance')) {
            echo '系统维护中';
            exit;
        }
        $this->guard('student');
        $paper = new Paper();
        if ($this->request->isPost()) {
            try {
                if (!$paper->flag('allow_wizard') && $this->request->post('entry_mode') === 'wizard') {
                    $this->app->session->set($this->authSessionKey('student', 'flash_error'), '一条龙已关闭');
                    $this->redirect('/student/home/fresh.html');
                }
                $id = $paper->create($this->uid(), $this->request->post());
                $mode = $this->request->post('entry_mode') === 'workbench' ? 'literature' : 'wizard';
                $this->redirect('/student/work/' . $mode . '.html?id=' . $id);
            } catch (PaperException $e) {
                $this->flashError($e);
            }
        }
        $this->render('student', 'fresh', [
            'title' => '新建稿件',
            'packs' => $paper->catalog(),
            'allowWizard' => $paper->flag('allow_wizard'),
            'balance' => $paper->balance($this->uid()),
        ]);
    }

    public function billing()
    {
        if ((new Paper())->flag('maintenance')) {
            echo '系统维护中';
            exit;
        }
        $this->guard('student');
        $paper = new Paper();
        $this->render('student', 'billing', [
            'title' => '余额与流水',
            'balance' => $paper->balance($this->uid()),
            'rows' => Db::name('mvp_quota_ledgers')->where('user_id', $this->uid())->order('id desc')->limit(50)->select()->toArray(),
        ]);
    }
}
