<?php

declare(strict_types=1);

namespace app\student\controller;

use app\aipaper\controller\Portal;
use app\aipaper\service\Paper;
use app\aipaper\service\PaperException;
use app\aipaper\support\DemoSandbox;
use app\aipaper\support\Text;
use think\facade\Db;

class Work extends Portal
{
    private function boot(): array
    {
        if ((new Paper())->flag('maintenance')) {
            echo '系统维护中';
            exit;
        }
        $this->guard('student');
        $id = (int) $this->request->param('id');
        $paper = new Paper();
        try {
            $ms = $paper->manuscript($this->uid(), $id);
        } catch (PaperException $e) {
            abort(404, '稿件不存在');
        }
        return [$paper, $ms];
    }

    public function attr()
    {
        [$paper, $ms] = $this->boot();
        if ($this->request->isPost()) {
            try {
                $post = $this->request->post();
                $post['has_data'] = $this->request->post('has_data') ? 1 : 0;
                $paper->patchManuscript($this->uid(), (int) $ms['id'], $post);
                $this->flashOk('已保存');
            } catch (PaperException $e) {
                $this->flashError($e);
            }
            $this->redirect('/student/work/attr.html?id=' . $ms['id']);
        }
        $snap = $paper->snapshot((int) $ms['pack_snapshot_id']);
        $tpl = '';
        if (!empty($ms['requirement_snapshot_id'])) {
            $tplRow = Db::name('mvp_requirement_snapshots')->where('id', (int) $ms['requirement_snapshot_id'])->find();
            $tpl = Text::repairUtf8Mojibake((string) ($tplRow['name_zh'] ?? ''));
        }
        $verify = Db::name('mvp_verify_reports')->where('manuscript_id', $ms['id'])->order('id desc')->find();
        $verifyPass = '还没有核对';
        if ($verify) {
            $blocked = (int) Db::name('mvp_verify_issues')->where('report_id', $verify['id'])->where('severity', 'block')->count();
            $verifyPass = $blocked > 0 ? '未通过' : '通过';
        }
        $litVer = 0;
        if (!empty($ms['literature_version_id'])) {
            $litVer = (int) Db::name('mvp_literature_versions')->where('id', (int) $ms['literature_version_id'])->value('version_no');
        }
        $this->render('student', 'attr', [
            'title' => '稿件属性', 'ms' => $ms, 'snap' => $snap, 'templateName' => $tpl,
            'verifyPass' => $verifyPass, 'litVer' => $litVer,
            'balance' => $paper->balance($this->uid()),
            'showData' => ($snap['sandbox_mode'] ?? '') === 'on' && (int) $ms['has_data'] === 1,
        ]);
    }

    public function wizard()
    {
        [$paper, $ms] = $this->boot();
        if ($this->request->isPost()) {
            $act = (string) $this->request->post('act');
            try {
                if ($act === 'next') {
                    $paper->confirmWizard($this->uid(), (int) $ms['id']);
                    $this->flashOk('已进入下一步');
                } elseif ($act === 'mock_step') {
                    $msg = $paper->wizardMockStep($this->uid(), (int) $ms['id'], true);
                    $this->flashOk('Mock：' . $msg);
                } elseif ($act === 'mock_all') {
                    $msg = $paper->wizardMockThrough($this->uid(), (int) $ms['id']);
                    $this->flashOk('一条龙 Mock 完成：' . $msg);
                } else {
                    $paper->wizard($this->uid(), (int) $ms['id'], (string) $this->request->post('step_key'));
                }
            } catch (PaperException $e) {
                $this->flashError($e);
            }
            $this->redirect('/student/work/wizard.html?id=' . $ms['id']);
        }
        $snap = $paper->snapshot((int) $ms['pack_snapshot_id']);
        $sess = Db::name('mvp_wizard_sessions')->where('manuscript_id', $ms['id'])->find();
        $this->render('student', 'wizard', [
            'title' => '一条龙', 'ms' => $ms, 'sess' => $sess,
            'steps' => $paper->stepsFor($snap, (string) $ms['scene_key'], (bool) $ms['has_data']),
            'balance' => $paper->balance($this->uid()),
            'showData' => ($snap['sandbox_mode'] ?? '') === 'on' && (int) $ms['has_data'] === 1,
        ]);
    }

    public function literature()
    {
        [$paper, $ms] = $this->boot();
        $this->act($paper, $ms, function (Paper $paper, array $ms) {
            $act = (string) $this->request->post('act');
            $id = (int) $ms['id'];
            if ($act === 'search') {
                $paper->search($this->uid(), $id, (string) $this->request->post('q'), (array) $this->request->post('sources', []), (int) $this->request->post('year_from') ?: null, (int) $this->request->post('year_to') ?: null);
            } elseif ($act === 'include') {
                $paper->includeHit($this->uid(), $id, (int) $this->request->post('hit_id'));
            } elseif ($act === 'upload') {
                $file = $this->request->file('pdf');
                $name = $file ? $file->getOriginalName() : 'bad.pdf';
                $paper->uploadPdf($this->uid(), $id, $name, 'storage/mvp/' . $name);
            } elseif ($act === 'patch') {
                $paper->patchItem($this->uid(), $id, (int) $this->request->post('item_id'), (string) $this->request->post('title'), (int) $this->request->post('year'));
            } elseif ($act === 'exclude') {
                $paper->excludeItem($this->uid(), $id, (int) $this->request->post('item_id'));
            } elseif ($act === 'freeze') {
                $paper->freeze($this->uid(), $id);
            }
        });
        $fresh = $paper->manuscript($this->uid(), (int) $ms['id']);
        $snap = $paper->snapshot((int) $fresh['pack_snapshot_id']);
        $this->render('student', 'literature', [
            'title' => '文献', 'ms' => $fresh,
            'hits' => $paper->hits((int) $ms['id']), 'items' => $paper->items((int) $ms['id']),
            'sources' => $snap['sources'], 'balance' => $paper->balance($this->uid()),
            'showData' => ($snap['sandbox_mode'] ?? '') === 'on' && (int) $fresh['has_data'] === 1,
        ]);
    }

    public function matrix()
    {
        [$paper, $ms] = $this->boot();
        $this->act($paper, $ms, function (Paper $paper, array $ms) {
            if ($this->request->post('act') === 'generate') {
                $paper->generateMatrix($this->uid(), (int) $ms['id']);
            } else {
                $paper->patchMatrix($this->uid(), (int) $ms['id'], (int) $this->request->post('row_id'), $this->request->post());
            }
        });
        $this->page($paper, $ms, 'matrix', ['rows' => $paper->matrix((int) $ms['id'])]);
    }

    public function topic()
    {
        [$paper, $ms] = $this->boot();
        $this->act($paper, $ms, function (Paper $paper, array $ms) {
            if ($this->request->post('act') === 'generate') {
                $paper->generateTopic($this->uid(), (int) $ms['id']);
            } else {
                $paper->selectTopic($this->uid(), (int) $ms['id'], (int) $this->request->post('option_id'), (string) $this->request->post('title'));
            }
        });
        $this->page($paper, $ms, 'topic', [
            'options' => Db::name('mvp_topic_options')->where('manuscript_id', $ms['id'])->select()->toArray(),
            'gaps' => Db::name('mvp_topic_gaps')->where('manuscript_id', $ms['id'])->select()->toArray(),
        ]);
    }

    public function review()
    {
        [$paper, $ms] = $this->boot();
        $this->act($paper, $ms, function (Paper $paper, array $ms) {
            $act = (string) $this->request->post('act');
            if ($act === 'generate') {
                $paper->generateReview($this->uid(), (int) $ms['id']);
            } elseif ($act === 'confirm') {
                $paper->confirmReview($this->uid(), (int) $ms['id']);
            } else {
                $paper->saveReview($this->uid(), (int) $ms['id'], (string) $this->request->post('body_md'));
            }
        });
        $this->page($paper, $ms, 'review', ['review' => Db::name('mvp_reviews')->where('manuscript_id', $ms['id'])->find()]);
    }

    public function plan()
    {
        [$paper, $ms] = $this->boot();
        $this->act($paper, $ms, function (Paper $paper, array $ms) {
            $act = (string) $this->request->post('act');
            if ($act === 'generate') {
                $paper->generatePlan($this->uid(), (int) $ms['id']);
            } elseif ($act === 'confirm') {
                $paper->confirmPlan($this->uid(), (int) $ms['id']);
            } else {
                $paper->savePlan($this->uid(), (int) $ms['id'], $this->request->post());
            }
        });
        $this->page($paper, $ms, 'plan', ['plan' => Db::name('mvp_plans')->where('manuscript_id', $ms['id'])->find()]);
    }

    public function data()
    {
        [$paper, $ms] = $this->boot();
        $this->act($paper, $ms, function (Paper $paper, array $ms) {
            $act = (string) $this->request->post('act', '');
            if ($act === 'run') {
                $paper->sandbox($this->uid(), (int) $ms['id'], (string) $this->request->post('chart', 'bar'));
            } elseif ($act === 'upload') {
                $csv = (string) $this->request->post('csv', '');
                if (trim($csv) === '') {
                    throw new PaperException('VALIDATION', '请粘贴或填写 CSV 内容');
                }
                $paper->uploadData($this->uid(), (int) $ms['id'], 'storage/mvp/data.csv', $csv);
            } elseif ($act === 'load_demo') {
                $paper->uploadData($this->uid(), (int) $ms['id'], 'storage/mvp/demo_sandbox.csv', DemoSandbox::csv());
            }
        });
        $files = Db::name('mvp_data_files')->where('manuscript_id', $ms['id'])->order('id', 'desc')->select()->toArray();
        $this->page($paper, $ms, 'data', [
            'files' => $files,
            'latestFile' => $files[0] ?? null,
            'demoCsv' => DemoSandbox::csv(),
            'runs' => Db::name('mvp_sandbox_runs')->where('manuscript_id', $ms['id'])->order('id', 'desc')->select()->toArray(),
        ]);
    }

    public function claims()
    {
        [$paper, $ms] = $this->boot();
        $this->act($paper, $ms, function (Paper $paper, array $ms) {
            $act = (string) $this->request->post('act');
            if ($act === 'generate') {
                $paper->generateClaims($this->uid(), (int) $ms['id']);
            } elseif ($act === 'confirm') {
                $paper->confirmClaims($this->uid(), (int) $ms['id']);
            } elseif ($act === 'save') {
                $rows = [];
                $titles = (array) $this->request->post('title', []);
                $codes = (array) $this->request->post('code', []);
                $statuses = (array) $this->request->post('status', []);
                $matrixIds = (array) $this->request->post('matrix_row_id', []);
                $runIds = (array) $this->request->post('sandbox_run_id', []);
                foreach ($titles as $i => $title) {
                    if (trim((string) $title) === '') {
                        continue;
                    }
                    $rows[] = [
                        'code' => (string) ($codes[$i] ?? ''),
                        'title' => (string) $title,
                        'status' => (string) ($statuses[$i] ?? 'missing'),
                        'matrix_row_id' => (int) ($matrixIds[$i] ?? 0),
                        'sandbox_run_id' => (int) ($runIds[$i] ?? 0),
                    ];
                }
                $paper->saveClaims($this->uid(), (int) $ms['id'], $rows);
            }
        });
        $this->page($paper, $ms, 'claims', ['claims' => Db::name('mvp_claims')->where('manuscript_id', $ms['id'])->select()->toArray()]);
    }

    public function write()
    {
        [$paper, $ms] = $this->boot();
        $this->act($paper, $ms, function (Paper $paper, array $ms) {
            $act = (string) $this->request->post('act');
            $key = (string) $this->request->post('section_key');
            if ($act === 'generate') {
                $paper->generateSection($this->uid(), (int) $ms['id'], $key);
            } elseif ($act === 'lock') {
                $paper->lockSpan($this->uid(), (int) $ms['id'], $key, (string) $this->request->post('span_id', 'p1'), true);
            } elseif ($act === 'diff') {
                $paper->diff($this->uid(), (int) $ms['id'], $key, (string) $this->request->post('instruction'));
            } elseif ($act === 'resolve') {
                $paper->resolveDiff($this->uid(), (int) $ms['id'], (int) $this->request->post('diff_id'), (string) $this->request->post('how'));
            } elseif ($act === 'terms') {
                $paper->saveTerms($this->uid(), (int) $ms['id'], [['zh' => $this->request->post('term_zh'), 'en' => $this->request->post('term_en')]]);
            } else {
                $paper->saveSection($this->uid(), (int) $ms['id'], $key, (string) $this->request->post('body_md'));
            }
        });
        $sections = Db::name('mvp_sections')->where('manuscript_id', $ms['id'])->select()->toArray();
        $snap = $paper->snapshot((int) $ms['pack_snapshot_id']);
        $scene = $snap['scenes'][$ms['scene_key']] ?? [];
        $order = $scene['section_keys'] ?? [];
        usort($sections, static function (array $a, array $b) use ($order): int {
            $ia = array_search($a['section_key'], $order, true);
            $ib = array_search($b['section_key'], $order, true);
            $ia = $ia === false ? 999 : (int) $ia;
            $ib = $ib === false ? 999 : (int) $ib;

            return $ia <=> $ib;
        });
        $activeSection = (string) $this->request->param('section', '');
        if ($activeSection === '' && $sections !== []) {
            $activeSection = (string) $sections[0]['section_key'];
        }
        $litVer = 0;
        if (!empty($ms['literature_version_id'])) {
            $litVer = (int) Db::name('mvp_literature_versions')->where('id', (int) $ms['literature_version_id'])->value('version_no');
        }
        $items = $paper->items((int) $ms['id']);
        $this->page($paper, $ms, 'write', [
            'sections' => $sections,
            'activeSection' => $activeSection,
            'litVer' => $litVer,
            'claimsOk' => Db::name('mvp_claims')->where('manuscript_id', $ms['id'])->count() > 0,
            'diffs' => Db::name('mvp_diffs')->where('manuscript_id', $ms['id'])->select()->toArray(),
            'terms' => Db::name('mvp_terms')->where('manuscript_id', $ms['id'])->select()->toArray(),
            'items' => $items,
            'citeCount' => count($items),
        ]);
    }

    public function verify()
    {
        [$paper, $ms] = $this->boot();
        $this->act($paper, $ms, function (Paper $paper, array $ms) {
            if ($this->request->post('act') === 'waive') {
                $paper->waive($this->uid(), (int) $ms['id'], (int) $this->request->post('issue_id'), (string) $this->request->post('reason'));
            } else {
                $paper->verify($this->uid(), (int) $ms['id'], (string) $this->request->post('section_key', ''));
            }
        });
        $report = Db::name('mvp_verify_reports')->where('manuscript_id', $ms['id'])->order('id desc')->find();
        $issues = $report ? Db::name('mvp_verify_issues')->where('report_id', $report['id'])->select()->toArray() : [];
        $this->page($paper, $ms, 'verify', ['report' => $report, 'issues' => $issues]);
    }

    public function guide()
    {
        [$paper, $ms] = $this->boot();
        $this->act($paper, $ms, function (Paper $paper, array $ms) {
            if ($this->request->post('act') === 'confirm') {
                $paper->confirmGuideline($this->uid(), (int) $ms['id'], (array) $this->request->post('item_ids', []));
            } else {
                $paper->uploadGuideline($this->uid(), (int) $ms['id'], 'storage/mvp/guide.pdf');
            }
        });
        $this->page($paper, $ms, 'guide', [
            'items' => Db::name('mvp_guideline_items')->where('manuscript_id', $ms['id'])->select()->toArray(),
        ]);
    }

    public function export()
    {
        [$paper, $ms] = $this->boot();
        $export = null;
        if ($this->request->isPost()) {
            try {
                $export = $paper->export($this->uid(), (int) $ms['id'], (array) $this->request->post('formats', ['md', 'bibtex']));
                $this->flashOk('导出 ' . $export['gate_status']);
            } catch (PaperException $e) {
                $this->flashError($e);
            }
            $this->redirect('/student/work/export.html?id=' . $ms['id']);
        }
        $this->page($paper, $ms, 'export', [
            'exports' => Db::name('mvp_exports')->where('manuscript_id', $ms['id'])->order('id desc')->select()->toArray(),
        ]);
    }

    public function download()
    {
        [$paper, $ms] = $this->boot();
        $row = Db::name('mvp_exports')->where('id', (int) $this->request->get('export_id'))->where('manuscript_id', $ms['id'])->find();
        if (!$row) {
            abort(404);
        }
        $abs = dirname(__DIR__, 5) . '/' . $row['file_uri'];
        if (!is_file($abs)) {
            $abs = dirname(__DIR__, 4) . '/' . $row['file_uri'];
        }
        if (!is_file($abs)) {
            abort(404, '文件不存在');
        }
        header('Content-Type: text/markdown');
        readfile($abs);
        exit;
    }

    public function remove()
    {
        [$paper, $ms] = $this->boot();
        $paper->deleteManuscript($this->uid(), (int) $ms['id']);
        $this->redirect('/student/home/index.html');
    }

    private function act(Paper $paper, array $ms, callable $fn): void
    {
        if (!$this->request->isPost()) {
            return;
        }
        try {
            $fn($paper, $ms);
            $this->flashOk('已保存');
        } catch (PaperException $e) {
            $this->flashError($e);
        }
        $action = $this->request->action();
        $this->redirect('/student/work/' . $action . '.html?id=' . $ms['id']);
    }

    private function page(Paper $paper, array $ms, string $view, array $extra): void
    {
        $ms = $paper->manuscript($this->uid(), (int) $ms['id']);
        $snap = $paper->snapshot((int) $ms['pack_snapshot_id']);
        $titles = [
            'matrix' => '精读矩阵', 'topic' => '选题与查新', 'review' => '综述', 'plan' => '方案',
            'data' => '数据与沙箱', 'claims' => '论点账本', 'write' => '写作', 'verify' => '核对',
            'guide' => '规范清单', 'export' => '导出',
        ];
        $this->render('student', $view, $extra + [
            'title' => $titles[$view] ?? $view, 'ms' => $ms, 'balance' => $paper->balance($this->uid()),
            'showData' => ($snap['sandbox_mode'] ?? '') === 'on' && (int) $ms['has_data'] === 1,
        ]);
    }
}
