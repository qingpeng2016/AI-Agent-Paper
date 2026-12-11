<?php

declare(strict_types=1);

namespace app\super\controller;

use app\aipaper\controller\Portal;
use app\aipaper\service\AdminDesk;
use app\aipaper\service\Paper;
use app\aipaper\service\PaperException;
use think\facade\Db;

class Desk extends Portal
{
    private function boot(): array
    {
        $user = $this->guard('super');
        return [$user, new AdminDesk(), new Paper()];
    }

    public function index()
    {
        [$user, $desk] = $this->boot();
        $this->render('super', 'home', ['title' => '看板', 'summary' => $desk->summary(), 'role' => $user['role'] ?? '']);
    }

    public function packs()
    {
        [$user, $desk] = $this->boot();
        if ($this->request->isPost()) {
            $this->try(function () use ($user, $desk) {
                $act = (string) $this->request->post('act');
                if ($act === 'publish') {
                    $desk->publishPack((int) $user['id'], (int) $this->request->post('id'));
                } elseif ($act === 'offline') {
                    $desk->offlinePack((int) $user['id'], (int) $this->request->post('id'));
                } else {
                    $desk->savePack((int) $user['id'], [
                        'id' => (int) $this->request->post('id'),
                        'code' => (string) $this->request->post('code'),
                        'name_zh' => (string) $this->request->post('name_zh'),
                        'name_en' => (string) $this->request->post('name_en'),
                        'sources' => (array) $this->request->post('sources', []),
                        'sandbox_mode' => (string) $this->request->post('sandbox_mode'),
                        'blurb_zh' => (string) $this->request->post('blurb_zh'),
                        'blurb_en' => (string) $this->request->post('blurb_en'),
                        'degrees' => (array) $this->request->post('degrees', ['master']),
                        'label_zh' => [], 'label_en' => [],
                    ]);
                }
            });
            $act = (string) $this->request->post('act');
            $saveId = (int) $this->request->post('id');
            $url = '/super/desk/packs.html';
            if ($saveId > 0 && $act !== 'publish' && $act !== 'offline') {
                $url .= '?edit=' . $saveId;
            }
            $this->redirect($url);
        }
        $this->render('super', 'packs', [
            'title' => '草稿列表',
            'packs' => Db::name('mvp_discipline_packs')->select()->toArray(),
            'scenes' => Db::name('mvp_scene_templates')->select()->toArray(),
            'role' => $user['role'] ?? '',
            'editPackId' => (int) $this->request->get('edit'),
        ]);
    }

    public function scenes()
    {
        [$user, $desk] = $this->boot();
        if ($this->request->isPost()) {
            $this->try(function () use ($user, $desk) {
                $desk->saveScene((int) $user['id'], [
                    'pack_id' => (int) $this->request->post('pack_id'),
                    'scene_key' => (string) $this->request->post('scene_key'),
                    'name_zh' => (string) $this->request->post('name_zh'),
                    'name_en' => (string) $this->request->post('name_en'),
                    'steps' => array_filter(explode(',', (string) $this->request->post('steps'))),
                    'sections' => array_filter(explode(',', (string) $this->request->post('sections'))),
                    'confirm' => array_filter(explode(',', (string) $this->request->post('confirm'))),
                    'export_block' => $this->request->post('export_block'),
                    'default_target_words' => (int) $this->request->post('default_target_words', 8000),
                    'allow_has_data' => $this->request->post('allow_has_data'),
                    'requirement_template_id' => (int) $this->request->post('requirement_template_id'),
                ]);
            });
            $this->redirect('/super/desk/scenes.html');
        }
        $this->render('super', 'scenes', [
            'title' => '场景列表',
            'scenes' => Db::name('mvp_scene_templates')->select()->toArray(),
            'packs' => Db::name('mvp_discipline_packs')->select()->toArray(),
            'templates' => Db::name('mvp_requirement_templates')->select()->toArray(),
        ]);
    }

    public function templates()
    {
        [$user, $desk] = $this->boot();
        if ($this->request->isPost()) {
            $this->try(function () use ($user, $desk) {
                if ($this->request->post('act') === 'publish') {
                    $desk->publishTemplate((int) $user['id'], (int) $this->request->post('id'));
                    return;
                }
                $desk->requireRole((int) $user['id'], ['editor', 'operator']);
                $code = (string) $this->request->post('code');
                if (Db::name('mvp_requirement_templates')->where('code', $code)->find()) {
                    throw new PaperException('VALIDATION', '编码已存在');
                }
                $now = (new Paper())->now();
                $id = (int) Db::name('mvp_requirement_templates')->insertGetId([
                    'code' => (string) $this->request->post('code'),
                    'name_zh' => (string) $this->request->post('name_zh'),
                    'name_en' => (string) $this->request->post('name_en'),
                    'status' => 'draft', 'created_at' => $now, 'updated_at' => $now,
                ]);
                Db::name('mvp_requirement_items')->insert([
                    'template_id' => $id, 'item_key' => 'length', 'title_zh' => '篇幅', 'title_en' => 'Length',
                    'rule_json' => json_encode(['type' => 'max_length', 'zh_chars' => 20000, 'en_words' => 8000]),
                    'block_export' => 1, 'sort' => 1,
                ]);
            });
            $tplId = (int) $this->request->post('id');
            $url = '/super/desk/templates.html';
            if ($tplId > 0 && $this->request->post('act') !== 'publish') {
                $url .= '?items=' . $tplId;
            }
            $this->redirect($url);
        }
        $rows = Db::name('mvp_requirement_templates')->order('id asc')->select()->toArray();
        $templateItems = [];
        foreach ($rows as $row) {
            $templateItems[(int) $row['id']] = Db::name('mvp_requirement_items')
                ->where('template_id', (int) $row['id'])
                ->order('sort asc')
                ->select()
                ->toArray();
        }
        $this->render('super', 'templates', [
            'title' => '模板列表',
            'rows' => $rows,
            'templateItems' => $templateItems,
            'itemsTplId' => (int) $this->request->get('items'),
        ]);
    }

    public function models()
    {
        [$user, $desk] = $this->boot();
        if ($this->request->isPost()) {
            $this->try(function () use ($user, $desk) {
                $desk->saveRoute((int) $user['id'], (string) $this->request->post('route_key'), $this->request->post());
            });
            $saved = (string) $this->request->post('route_key');
            $this->redirect('/super/desk/models.html?route=' . ($saved === 'verifier' ? 'verifier' : 'writer'));
        }
        $route = (string) $this->request->get('route');
        $this->render('super', 'models', [
            'title' => $route === 'verifier' ? '核对路由' : ($route === 'writer' ? '写作路由' : '模型路由'),
            'routes' => Db::name('mvp_model_routes')->select()->toArray(),
        ]);
    }

    public function quota()
    {
        [$user, $desk, $paper] = $this->boot();
        if ($this->request->isPost()) {
            $this->try(function () use ($user, $desk, $paper) {
                $desk->requireRole((int) $user['id'], ['operator']);
                if ($this->request->post('act') === 'setting') {
                    Db::name('mvp_settings')->where('skey', 'signup_grant_runs')->update([
                        'svalue' => (string) max(0, (int) $this->request->post('runs')),
                        'updated_at' => $paper->now(),
                    ]);
                    return;
                }
                $uid = (int) $this->request->post('user_id');
                $paper->grant($uid, (int) $this->request->post('delta'), 'admin_grant', (string) $this->request->post('note'));
            });
            $this->redirect('/super/desk/quota.html');
        }
        $this->render('super', 'quota', [
            'title' => '注册赠送',
            'grant' => $paper->signupGrant(),
            'users' => Db::name('mvp_quota_accounts')->select()->toArray(),
        ]);
    }

    public function flags()
    {
        [$user, $desk, $paper] = $this->boot();
        if ($this->request->isPost()) {
            $this->try(function () use ($user, $desk, $paper) {
                $desk->requireRole((int) $user['id'], ['operator']);
                Db::name('mvp_feature_flags')->where('flag_key', (string) $this->request->post('flag_key'))->update([
                    'enabled' => $this->request->post('enabled') ? 1 : 0,
                    'updated_by' => $user['id'],
                    'updated_at' => $paper->now(),
                ]);
            });
            $this->redirect('/super/desk/flags.html');
        }
        $this->render('super', 'flags', ['title' => '开关', 'flags' => Db::name('mvp_feature_flags')->select()->toArray()]);
    }

    public function pack()
    {
        $this->guard('super');
        $id = (int) $this->request->param('id');
        if ($id < 1) {
            $id = (int) Db::name('mvp_discipline_packs')->order('id asc')->value('id');
        }
        $this->redirect('/super/desk/packs.html' . ($id > 0 ? '?edit=' . $id : ''));
    }

    public function items()
    {
        [$user, $desk] = $this->boot();
        $id = (int) $this->request->param('id');
        if ($this->request->isPost()) {
            if ($id < 1) {
                $id = (int) Db::name('mvp_requirement_templates')->order('id asc')->value('id');
            }
            $this->try(function () use ($user, $desk, $id) {
                $desk->requireRole((int) $user['id'], ['editor', 'operator']);
                $tpl = Db::name('mvp_requirement_templates')->where('id', $id)->find();
                if (!$tpl) {
                    throw new PaperException('NOT_FOUND', '模板不存在');
                }
                if (($tpl['status'] ?? '') === 'published') {
                    throw new PaperException('VALIDATION', '已发布模板不能改条目，请新建一版');
                }
                $titles = (array) $this->request->post('title_zh', []);
                $ens = (array) $this->request->post('title_en', []);
                foreach ($titles as $itemId => $title) {
                    Db::name('mvp_requirement_items')->where('id', (int) $itemId)->where('template_id', $id)->update([
                        'title_zh' => mb_substr((string) $title, 0, 255),
                        'title_en' => mb_substr((string) ($ens[$itemId] ?? ''), 0, 255),
                    ]);
                }
            });
            $this->redirect('/super/desk/templates.html?items=' . $id);
        }
        if ($id < 1) {
            $id = (int) Db::name('mvp_requirement_templates')->order('id asc')->value('id');
        }
        $this->redirect('/super/desk/templates.html' . ($id > 0 ? '?items=' . $id : ''));
    }

    public function adjust()
    {
        [$user, $desk, $paper] = $this->boot();
        if ($this->request->isPost()) {
            $this->try(function () use ($user, $desk, $paper) {
                $desk->requireRole((int) $user['id'], ['operator']);
                $paper->grant((int) $this->request->post('user_id'), (int) $this->request->post('delta'), 'admin_grant', (string) $this->request->post('note'));
            });
            $this->redirect('/super/desk/adjust.html');
        }
        $this->render('super', 'adjust', [
            'title' => '手工加额度',
            'users' => Db::name('mvp_quota_accounts')->select()->toArray(),
        ]);
    }

    public function users()
    {
        [$user, $desk] = $this->boot();
        if ($this->request->isPost()) {
            $this->try(function () use ($user, $desk) {
                $desk->requireRole((int) $user['id'], ['operator']);
                Db::name('mvp_user_profiles')->where('user_id', (int) $this->request->post('user_id'))->update(['disabled' => 1]);
            });
            $this->redirect('/super/desk/users.html');
        }
        $rows = Db::name('mvp_user_profiles')->alias('p')
            ->leftJoin('mvp_quota_accounts q', 'q.user_id=p.user_id')
            ->field('p.user_id,p.email,p.phone,p.degree,p.disabled,p.created_at,q.balance_runs')
            ->select()->toArray();
        $this->render('super', 'users', ['title' => '用户', 'rows' => $rows]);
    }

    public function papers()
    {
        $this->boot();
        $status = (string) $this->request->get('status', '');
        $query = Db::name('mvp_manuscripts')->whereNull('deleted_at')
            ->field('id,user_id,title,status,scene_key,updated_at');
        if ($status !== '') {
            $query->where('status', $status);
        }
        $rows = $query->order('id desc')->select()->toArray();
        foreach ($rows as &$m) {
            $m['title'] = mb_substr((string) $m['title'], 0, 20);
        }
        $this->render('super', 'papers', ['title' => '稿件', 'rows' => $rows, 'status' => $status]);
    }

    public function runs()
    {
        $this->boot();
        $this->render('super', 'runs', [
            'title' => '步骤运行',
            'rows' => Db::name('mvp_step_runs')->order('id desc')->limit(50)
                ->field('id,manuscript_id,step_key,status,engine,error_message,created_at')->select()->toArray(),
        ]);
    }

    public function publishes()
    {
        $this->boot();
        $this->render('super', 'publishes', [
            'title' => '发布记录',
            'rows' => Db::name('mvp_publish_logs')->order('id desc')->limit(50)->select()->toArray(),
        ]);
    }

    public function ops()
    {
        [$user, $desk] = $this->boot();
        if ($this->request->isPost()) {
            $this->try(function () use ($user, $desk) {
                $desk->requireRole((int) $user['id'], ['operator']);
                Db::name('mvp_user_profiles')->where('user_id', (int) $this->request->post('user_id'))->update(['disabled' => 1]);
            });
            $this->redirect('/super/desk/ops.html');
        }
        $manuscripts = Db::name('mvp_manuscripts')->whereNull('deleted_at')
            ->field('id,user_id,title,status,scene_key,updated_at')->select()->toArray();
        foreach ($manuscripts as &$m) {
            $m['title'] = mb_substr((string) $m['title'], 0, 20);
        }
        $this->render('super', 'ops', [
            'title' => '运维',
            'summary' => $desk->summary(),
            'users' => Db::name('mvp_user_profiles')->select()->toArray(),
            'manuscripts' => $manuscripts,
            'runs' => Db::name('mvp_step_runs')->order('id desc')->limit(30)->field('id,manuscript_id,step_key,status,engine,error_message,created_at')->select()->toArray(),
        ]);
    }

    private function try(callable $fn): void
    {
        try {
            $fn();
            $this->flashOk('已保存');
        } catch (PaperException $e) {
            $this->flashError($e);
        }
    }
}
