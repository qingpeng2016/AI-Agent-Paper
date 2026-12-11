<?php

declare(strict_types=1);

namespace app\aipaper\service;

use app\aipaper\support\DemoSandbox;
use think\facade\Db;

final class Paper
{
    private const STEPS = ['intake', 'guideline', 'literature', 'matrix', 'topic', 'review', 'plan', 'data', 'claims', 'write', 'verify', 'export'];

    public function now(): string
    {
        return date('Y-m-d H:i:s.v');
    }

    public function flag(string $key): bool
    {
        $row = Db::name('mvp_feature_flags')->where('flag_key', $key)->find();
        return $row && (int) $row['enabled'] === 1;
    }

    public function balance(int $userId): int
    {
        $row = Db::name('mvp_quota_accounts')->where('user_id', $userId)->find();
        return $row ? (int) $row['balance_runs'] : 0;
    }

    public function grant(int $userId, int $delta, string $reason, string $note = '', ?string $refType = null, ?int $refId = null): void
    {
        Db::transaction(function () use ($userId, $delta, $reason, $note, $refType, $refId) {
            $row = Db::name('mvp_quota_accounts')->where('user_id', $userId)->lock(true)->find();
            $bal = $row ? (int) $row['balance_runs'] : 0;
            $next = $bal + $delta;
            if ($next < 0) {
                throw new PaperException('QUOTA', '额度不足');
            }
            if ($row) {
                Db::name('mvp_quota_accounts')->where('user_id', $userId)->update(['balance_runs' => $next, 'updated_at' => $this->now()]);
            } else {
                Db::name('mvp_quota_accounts')->insert(['user_id' => $userId, 'balance_runs' => $next, 'updated_at' => $this->now()]);
            }
            Db::name('mvp_quota_ledgers')->insert([
                'user_id' => $userId, 'delta' => $delta, 'balance_after' => $next, 'reason' => $reason,
                'ref_type' => $refType, 'ref_id' => $refId, 'note' => $note, 'created_at' => $this->now(),
            ]);
        });
    }

    public function signupGrant(): int
    {
        $row = Db::name('mvp_settings')->where('skey', 'signup_grant_runs')->find();
        return $row ? (int) $row['svalue'] : 20;
    }

    public function catalog(): array
    {
        return Db::name('mvp_pack_snapshots')->alias('s')
            ->join('mvp_discipline_packs p', 'p.current_snapshot_id = s.id')
            ->where('p.status', 'published')
            ->field('s.id,s.version_no,s.payload_json,p.code,p.name_zh,p.name_en,p.blurb_zh')
            ->select()->toArray();
    }

    public function snapshot(int $id): array
    {
        $row = Db::name('mvp_pack_snapshots')->where('id', $id)->find();
        if (!$row) {
            throw new PaperException('NOT_FOUND', '学科包不存在');
        }
        $payload = json_decode((string) $row['payload_json'], true);
        if (!is_array($payload)) {
            throw new PaperException('VALIDATION', '快照损坏');
        }
        $payload['snapshot_id'] = (int) $row['id'];
        return $payload;
    }

    public function manuscripts(int $userId): array
    {
        return Db::name('mvp_manuscripts')->where('user_id', $userId)->whereNull('deleted_at')->order('id desc')->select()->toArray();
    }

    public function manuscript(int $userId, int $id): array
    {
        $row = Db::name('mvp_manuscripts')->where('id', $id)->where('user_id', $userId)->whereNull('deleted_at')->find();
        if (!$row) {
            throw new PaperException('NOT_FOUND', '稿件不存在');
        }
        return $row;
    }

    public function create(int $userId, array $in): int
    {
        $snap = $this->snapshot((int) $in['pack_snapshot_id']);
        $scene = $snap['scenes'][$in['scene_key']] ?? null;
        if (!$scene) {
            throw new PaperException('VALIDATION', '场景不在该快照内');
        }
        $title = trim((string) ($in['title'] ?? ''));
        if ($title === '') {
            throw new PaperException('VALIDATION', '标题必填');
        }
        if (mb_strlen($title) > 200) {
            throw new PaperException('VALIDATION', '标题最多 200 字');
        }
        $words = (int) ($in['target_words'] ?? 0);
        if ($words < 1) {
            throw new PaperException('VALIDATION', '目标字数必须为正整数');
        }
        $has = !empty($scene['allow_has_data']) && !empty($in['has_data']) ? 1 : 0;
        $id = (int) Db::name('mvp_manuscripts')->insertGetId([
            'user_id' => $userId,
            'pack_snapshot_id' => (int) $in['pack_snapshot_id'],
            'scene_key' => $in['scene_key'],
            'requirement_snapshot_id' => $scene['requirement_snapshot_id'] ?? null,
            'title' => $title,
            'writing_lang' => $in['writing_lang'] === 'en' ? 'en' : 'zh',
            'entry_mode' => $in['entry_mode'] === 'workbench' ? 'workbench' : 'wizard',
            'target_words' => $words,
            'has_data' => $has,
            'status' => 'draft',
            'created_at' => $this->now(),
            'updated_at' => $this->now(),
        ]);
        $steps = $this->stepsFor($snap, $in['scene_key'], (bool) $has);
        Db::name('mvp_wizard_sessions')->insert([
            'manuscript_id' => $id, 'step_key' => $steps[0], 'confirmed_json' => '{}', 'updated_at' => $this->now(),
        ]);
        $this->ensureSections($id, $scene['section_keys'], (bool) $has, ($snap['sandbox_mode'] ?? '') === 'on');
        return $id;
    }

    public function stepsFor(array $snap, string $sceneKey, bool $hasData): array
    {
        $steps = $snap['scenes'][$sceneKey]['steps'];
        if (!$hasData || ($snap['sandbox_mode'] ?? 'off') !== 'on') {
            $steps = array_values(array_filter($steps, static fn ($s) => $s !== 'data'));
        }
        return $steps;
    }

    private function ensureSections(int $id, array $keys, bool $hasData, bool $sandbox): void
    {
        foreach ($keys as $key) {
            $placeholder = ($key === 'result') ? 1 : 0;
            $body = $placeholder ? '待作者补充数据' : '';
            Db::name('mvp_sections')->insert([
                'manuscript_id' => $id, 'section_key' => $key, 'body_md' => $body,
                'placeholder' => $placeholder, 'updated_at' => $this->now(),
            ]);
        }
    }

    public function patchManuscript(int $userId, int $id, array $in): void
    {
        $ms = $this->manuscript($userId, $id);
        $data = ['updated_at' => $this->now(), 'status' => $ms['status'] === 'exported' ? 'in_progress' : $ms['status']];
        if (isset($in['title'])) {
            $data['title'] = mb_substr(trim((string) $in['title']), 0, 200);
        }
        if (isset($in['target_words'])) {
            $data['target_words'] = max(1, (int) $in['target_words']);
        }
        if (isset($in['writing_lang'])) {
            $data['writing_lang'] = $in['writing_lang'] === 'en' ? 'en' : 'zh';
        }
        if (array_key_exists('has_data', $in)) {
            $snap = $this->snapshot((int) $ms['pack_snapshot_id']);
            $allow = !empty($snap['scenes'][$ms['scene_key']]['allow_has_data']);
            $data['has_data'] = $allow && !empty($in['has_data']) ? 1 : 0;
            $result = Db::name('mvp_sections')->where('manuscript_id', $id)->where('section_key', 'result')->find();
            if ($result) {
                $ph = ((int) $data['has_data'] === 1 && ($snap['sandbox_mode'] ?? '') === 'on') ? 0 : 1;
                Db::name('mvp_sections')->where('id', $result['id'])->update([
                    'placeholder' => $ph,
                    'body_md' => $ph ? '待作者补充数据' : $result['body_md'],
                    'updated_at' => $this->now(),
                ]);
            }
        }
        Db::name('mvp_manuscripts')->where('id', $id)->update($data);
    }

    public function deleteManuscript(int $userId, int $id): void
    {
        $this->manuscript($userId, $id);
        Db::name('mvp_manuscripts')->where('id', $id)->update(['deleted_at' => $this->now()]);
    }

    public function copyManuscript(int $userId, int $id): int
    {
        $ms = $this->manuscript($userId, $id);
        $copy = $ms;
        unset($copy['id']);
        $copy['title'] = mb_substr($ms['title'] . ' 副本', 0, 200);
        $copy['status'] = 'draft';
        $copy['literature_version_id'] = null;
        $copy['plan_frozen_at'] = null;
        $copy['claims_confirmed_at'] = null;
        $copy['created_at'] = $this->now();
        $copy['updated_at'] = $this->now();
        $copy['deleted_at'] = null;
        $newId = (int) Db::name('mvp_manuscripts')->insertGetId($copy);
        $sections = Db::name('mvp_sections')->where('manuscript_id', $id)->select()->toArray();
        foreach ($sections as $sec) {
            unset($sec['id']);
            $sec['manuscript_id'] = $newId;
            $sec['body_md'] = (int) $sec['placeholder'] === 1 ? '待作者补充数据' : '';
            $sec['updated_at'] = $this->now();
            Db::name('mvp_sections')->insert($sec);
        }
        Db::name('mvp_wizard_sessions')->insert([
            'manuscript_id' => $newId, 'step_key' => 'intake', 'confirmed_json' => '{}', 'updated_at' => $this->now(),
        ]);
        return $newId;
    }

    private function charge(int $userId, int $msId, string $step, callable $work, bool $wizardDemo = false): array
    {
        $running = Db::name('mvp_step_runs')->where('manuscript_id', $msId)->where('step_key', $step)->where('status', 'running')->find();
        if ($running) {
            throw new PaperException('CONFLICT', '该步骤正在处理');
        }
        if (!$wizardDemo && $this->balance($userId) < 1) {
            throw new PaperException('QUOTA', '额度不足');
        }
        $runId = (int) Db::name('mvp_step_runs')->insertGetId([
            'manuscript_id' => $msId, 'user_id' => $userId, 'step_key' => $step, 'engine' => 'mock',
            'status' => 'running', 'model_name' => $this->routeName($step === 'verify' ? 'verifier' : 'writer'), 'created_at' => $this->now(),
        ]);
        try {
            $result = $work();
            if (!$wizardDemo) {
                $this->grant($userId, -1, 'step_run', $step, 'step_run', $runId);
            }
            if ($wizardDemo && is_array($result)) {
                $result['wizard_demo'] = true;
            }
            Db::name('mvp_step_runs')->where('id', $runId)->update([
                'status' => 'succeeded', 'result_json' => json_encode($result, JSON_UNESCAPED_UNICODE), 'finished_at' => $this->now(),
            ]);
            Db::name('mvp_manuscripts')->where('id', $msId)->update(['status' => 'in_progress', 'updated_at' => $this->now()]);
            return $result;
        } catch (\Throwable $e) {
            Db::name('mvp_step_runs')->where('id', $runId)->update([
                'status' => 'failed', 'error_message' => mb_substr($e->getMessage(), 0, 500), 'finished_at' => $this->now(),
            ]);
            throw $e;
        }
    }

    public function routeName(string $key): string
    {
        $row = Db::name('mvp_model_routes')->where('route_key', $key)->find();
        return $row['display_name'] ?? $key;
    }

    public function search(int $userId, int $msId, string $q, array $sources, ?int $y1, ?int $y2): void
    {
        $ms = $this->manuscript($userId, $msId);
        $snap = $this->snapshot((int) $ms['pack_snapshot_id']);
        $allow = $snap['sources'];
        $sources = array_values(array_intersect($sources, $allow));
        if (!$sources) {
            throw new PaperException('VALIDATION', '请选择已开放的文献源');
        }
        $this->charge($userId, $msId, 'literature_search', function () use ($msId, $q, $sources, $y1, $y2) {
            $sid = (int) Db::name('mvp_literature_searches')->insertGetId([
                'manuscript_id' => $msId, 'query_text' => mb_substr($q, 0, 500),
                'year_from' => $y1, 'year_to' => $y2, 'sources_json' => json_encode($sources), 'created_at' => $this->now(),
            ]);
            foreach (MockEngine::searchHits($sources, $q) as $hit) {
                $hit['search_id'] = $sid;
                $hit['manuscript_id'] = $msId;
                Db::name('mvp_literature_hits')->insert($hit);
            }
            return ['search_id' => $sid, 'count' => 8];
        });
    }

    public function hits(int $msId): array
    {
        return Db::name('mvp_literature_hits')->where('manuscript_id', $msId)->order('id desc')->limit(50)->select()->toArray();
    }

    public function includeHit(int $userId, int $msId, int $hitId): void
    {
        $ms = $this->manuscript($userId, $msId);
        $hit = Db::name('mvp_literature_hits')->where('id', $hitId)->where('manuscript_id', $msId)->find();
        if (!$hit) {
            throw new PaperException('NOT_FOUND', '检索记录不存在');
        }
        if ($hit['included_item_id']) {
            return;
        }
        $itemId = (int) Db::name('mvp_literature_items')->insertGetId([
            'manuscript_id' => $msId, 'user_id' => $userId, 'origin' => 'oa', 'source_code' => $hit['source_code'],
            'title' => $hit['title'], 'year' => $hit['year'], 'authors' => $hit['authors'], 'doi' => $hit['doi'],
            'source_lang' => 'en', 'parse_status' => 'parsed', 'included' => 1,
            'excerpt' => 'The study does not claim to be the first.', 'page_no' => 2, 'created_at' => $this->now(),
        ]);
        Db::name('mvp_literature_hits')->where('id', $hitId)->update(['included_item_id' => $itemId]);
        unset($ms);
    }

    public function uploadPdf(int $userId, int $msId, string $name, string $uri): int
    {
        $this->manuscript($userId, $msId);
        return (int) $this->charge($userId, $msId, 'literature_ingest', function () use ($userId, $msId, $name, $uri) {
            $parsed = MockEngine::ingest($name);
            $id = (int) Db::name('mvp_literature_items')->insertGetId([
                'manuscript_id' => $msId, 'user_id' => $userId, 'origin' => 'upload', 'title' => $parsed['title'],
                'year' => $parsed['year'], 'authors' => '', 'source_lang' => 'en', 'parse_status' => $parsed['parse_status'],
                'file_uri' => $uri, 'included' => $parsed['parse_status'] === 'parsed' ? 1 : 0,
                'excerpt' => $parsed['excerpt'], 'page_no' => $parsed['page_no'], 'created_at' => $this->now(),
            ]);
            return ['item_id' => $id, 'parse_status' => $parsed['parse_status']];
        })['item_id'];
    }

    public function patchItem(int $userId, int $msId, int $itemId, string $title, int $year): void
    {
        $this->manuscript($userId, $msId);
        $item = Db::name('mvp_literature_items')->where('id', $itemId)->where('manuscript_id', $msId)->find();
        if (!$item) {
            throw new PaperException('NOT_FOUND', '文献不存在');
        }
        if (trim($title) === '' || $year < 1900) {
            throw new PaperException('VALIDATION', '请补标题和年份');
        }
        Db::name('mvp_literature_items')->where('id', $itemId)->update([
            'title' => $title, 'year' => $year, 'parse_status' => 'parsed', 'included' => 1,
        ]);
    }

    public function excludeItem(int $userId, int $msId, int $itemId): void
    {
        $this->manuscript($userId, $msId);
        Db::name('mvp_literature_items')->where('id', $itemId)->where('manuscript_id', $msId)->update(['included' => 0]);
    }

    public function items(int $msId): array
    {
        return Db::name('mvp_literature_items')->where('manuscript_id', $msId)->order('id')->select()->toArray();
    }

    public function freeze(int $userId, int $msId): int
    {
        $this->manuscript($userId, $msId);
        $ids = Db::name('mvp_literature_items')->where('manuscript_id', $msId)->where('included', 1)->where('parse_status', 'parsed')->column('id');
        if (!$ids) {
            throw new PaperException('VALIDATION', '至少纳入一篇已解析文献');
        }
        $max = (int) Db::name('mvp_literature_versions')->where('manuscript_id', $msId)->max('version_no');
        $vid = (int) Db::name('mvp_literature_versions')->insertGetId([
            'manuscript_id' => $msId, 'version_no' => $max + 1, 'created_at' => $this->now(),
        ]);
        foreach ($ids as $itemId) {
            Db::name('mvp_literature_version_items')->insert(['version_id' => $vid, 'item_id' => $itemId]);
        }
        Db::name('mvp_manuscripts')->where('id', $msId)->update(['literature_version_id' => $vid, 'updated_at' => $this->now()]);
        return $vid;
    }

    public function generateMatrix(int $userId, int $msId): void
    {
        $ms = $this->manuscript($userId, $msId);
        if (!$ms['literature_version_id']) {
            throw new PaperException('VALIDATION', '请先锁定文献版本');
        }
        $this->charge($userId, $msId, 'matrix', function () use ($ms) {
            $vid = (int) $ms['literature_version_id'];
            $items = Db::name('mvp_literature_version_items')->alias('v')
                ->join('mvp_literature_items i', 'i.id=v.item_id')->where('v.version_id', $vid)->field('i.*')->select()->toArray();
            foreach ($items as $item) {
                $existing = Db::name('mvp_matrix_rows')->where('version_id', $vid)->where('item_id', $item['id'])->find();
                if ($existing && (int) $existing['locked'] === 1) {
                    continue;
                }
                $cell = MockEngine::matrixCell((string) $item['title']);
                $cell['manuscript_id'] = $ms['id'];
                $cell['version_id'] = $vid;
                $cell['item_id'] = $item['id'];
                if ($existing) {
                    Db::name('mvp_matrix_rows')->where('id', $existing['id'])->update($cell);
                } else {
                    Db::name('mvp_matrix_rows')->insert($cell);
                }
            }
            return ['version_id' => $vid];
        });
    }

    public function patchMatrix(int $userId, int $msId, int $rowId, array $in): void
    {
        $this->manuscript($userId, $msId);
        $row = Db::name('mvp_matrix_rows')->where('id', $rowId)->where('manuscript_id', $msId)->find();
        if (!$row) {
            throw new PaperException('NOT_FOUND', '矩阵行不存在');
        }
        $data = ['edited' => 1];
        foreach (['question', 'method', 'data_text', 'conclusion', 'limitation', 'excerpt'] as $k) {
            if (array_key_exists($k, $in)) {
                $data[$k] = (string) $in[$k];
            }
        }
        if (array_key_exists('locked', $in)) {
            $data['locked'] = !empty($in['locked']) ? 1 : 0;
        }
        Db::name('mvp_matrix_rows')->where('id', $rowId)->update($data);
    }

    public function matrix(int $msId): array
    {
        $ms = Db::name('mvp_manuscripts')->where('id', $msId)->find();
        if (!$ms || !$ms['literature_version_id']) {
            return [];
        }
        return Db::name('mvp_matrix_rows')->where('version_id', $ms['literature_version_id'])->select()->toArray();
    }

    public function generateTopic(int $userId, int $msId): void
    {
        $ms = $this->manuscript($userId, $msId);
        $this->charge($userId, $msId, 'topic', function () use ($ms) {
            Db::name('mvp_topic_options')->where('manuscript_id', $ms['id'])->delete();
            Db::name('mvp_topic_gaps')->where('manuscript_id', $ms['id'])->delete();
            foreach (['方向 A', '方向 B', '方向 C'] as $i => $title) {
                Db::name('mvp_topic_options')->insert([
                    'manuscript_id' => $ms['id'], 'title' => $title, 'note' => '数据与时间门槛：中等', 'created_at' => $this->now(),
                ]);
            }
            $item = $this->versionItemId($ms);
            if ($item) {
                Db::name('mvp_topic_gaps')->insert(['manuscript_id' => $ms['id'], 'body' => '缺少对照实验', 'ref_item_id' => $item]);
                Db::name('mvp_topic_gaps')->insert(['manuscript_id' => $ms['id'], 'body' => '样本量偏小', 'ref_item_id' => $item]);
            }
            return ['ok' => 1];
        });
    }

    private function versionItemId(array $ms): int
    {
        if (!$ms['literature_version_id']) {
            return 0;
        }
        return (int) Db::name('mvp_literature_version_items')->where('version_id', $ms['literature_version_id'])->value('item_id');
    }

    public function selectTopic(int $userId, int $msId, int $optionId, string $title): void
    {
        $this->manuscript($userId, $msId);
        if ($optionId) {
            $opt = Db::name('mvp_topic_options')->where('id', $optionId)->where('manuscript_id', $msId)->find();
            if (!$opt) {
                throw new PaperException('NOT_FOUND', '备选不存在');
            }
            $title = $opt['title'];
            Db::name('mvp_topic_options')->where('manuscript_id', $msId)->update(['selected' => 0]);
            Db::name('mvp_topic_options')->where('id', $optionId)->update(['selected' => 1]);
        }
        if (trim($title) === '') {
            throw new PaperException('VALIDATION', '标题不能为空');
        }
        Db::name('mvp_manuscripts')->where('id', $msId)->update(['title' => mb_substr($title, 0, 200), 'updated_at' => $this->now()]);
    }

    public function generateReview(int $userId, int $msId): void
    {
        $ms = $this->manuscript($userId, $msId);
        $item = $this->versionItemId($ms);
        if (!$item) {
            throw new PaperException('VALIDATION', '请先锁定文献版本');
        }
        $this->charge($userId, $msId, 'review', function () use ($ms, $item) {
            $body = MockEngine::review($item, (string) $ms['title']);
            $exists = Db::name('mvp_reviews')->where('manuscript_id', $ms['id'])->find();
            if ($exists) {
                Db::name('mvp_reviews')->where('manuscript_id', $ms['id'])->update(['body_md' => $body, 'updated_at' => $this->now()]);
            } else {
                Db::name('mvp_reviews')->insert(['manuscript_id' => $ms['id'], 'body_md' => $body, 'updated_at' => $this->now()]);
            }
            return ['ok' => 1];
        });
    }

    public function saveReview(int $userId, int $msId, string $body): void
    {
        $this->manuscript($userId, $msId);
        $exists = Db::name('mvp_reviews')->where('manuscript_id', $msId)->find();
        if ($exists) {
            Db::name('mvp_reviews')->where('manuscript_id', $msId)->update(['body_md' => $body, 'updated_at' => $this->now()]);
        } else {
            Db::name('mvp_reviews')->insert(['manuscript_id' => $msId, 'body_md' => $body, 'updated_at' => $this->now()]);
        }
    }

    public function confirmReview(int $userId, int $msId): void
    {
        $this->manuscript($userId, $msId);
        Db::name('mvp_reviews')->where('manuscript_id', $msId)->update(['confirmed_at' => $this->now()]);
    }

    public function generatePlan(int $userId, int $msId): void
    {
        $ms = $this->manuscript($userId, $msId);
        $this->charge($userId, $msId, 'plan', function () use ($msId, $ms) {
            $plan = MockEngine::plan((string) $ms['title']);
            $plan['updated_at'] = $this->now();
            $plan['manuscript_id'] = $msId;
            $exists = Db::name('mvp_plans')->where('manuscript_id', $msId)->find();
            if ($exists) {
                unset($plan['manuscript_id']);
                Db::name('mvp_plans')->where('manuscript_id', $msId)->update($plan);
            } else {
                Db::name('mvp_plans')->insert($plan);
            }
            return ['ok' => 1];
        });
    }

    public function savePlan(int $userId, int $msId, array $in): void
    {
        $this->manuscript($userId, $msId);
        $data = [
            'question' => (string) $in['question'], 'design_text' => (string) $in['design_text'],
            'metrics_text' => (string) $in['metrics_text'], 'data_needs' => (string) $in['data_needs'],
            'updated_at' => $this->now(),
        ];
        if (Db::name('mvp_plans')->where('manuscript_id', $msId)->find()) {
            Db::name('mvp_plans')->where('manuscript_id', $msId)->update($data);
        } else {
            $data['manuscript_id'] = $msId;
            Db::name('mvp_plans')->insert($data);
        }
    }

    public function confirmPlan(int $userId, int $msId): void
    {
        $this->manuscript($userId, $msId);
        Db::name('mvp_manuscripts')->where('id', $msId)->update(['plan_frozen_at' => $this->now()]);
    }

    public function uploadData(int $userId, int $msId, string $uri, string $csv): int
    {
        $ms = $this->manuscript($userId, $msId);
        $snap = $this->snapshot((int) $ms['pack_snapshot_id']);
        if (($snap['sandbox_mode'] ?? 'off') !== 'on' || !(int) $ms['has_data']) {
            throw new PaperException('VALIDATION', '当前稿件未开放沙箱');
        }
        $lines = array_values(array_filter(array_map('trim', explode("\n", $csv))));
        $cols = str_getcsv($lines[0] ?? 'score', ',', '"', '\\');
        $preview = [];
        foreach (array_slice($lines, 1, 30) as $line) {
            if ($line === '') {
                continue;
            }
            $preview[] = str_getcsv($line, ',', '"', '\\');
        }
        if ($preview === []) {
            throw new PaperException('VALIDATION', '除表头外至少一行数据');
        }
        return (int) Db::name('mvp_data_files')->insertGetId([
            'manuscript_id' => $msId, 'file_uri' => $uri, 'sha256' => hash('sha256', $csv),
            'columns_json' => json_encode($cols, JSON_UNESCAPED_UNICODE),
            'preview_json' => json_encode($preview, JSON_UNESCAPED_UNICODE),
            'created_at' => $this->now(),
        ]);
    }

    public function sandbox(int $userId, int $msId, string $chart): void
    {
        $ms = $this->manuscript($userId, $msId);
        $plan = Db::name('mvp_plans')->where('manuscript_id', $msId)->find();
        $file = Db::name('mvp_data_files')->where('manuscript_id', $msId)->order('id desc')->find();
        if (!$file) {
            throw new PaperException('VALIDATION', '请先上传数据');
        }
        $cols = json_decode((string) $file['columns_json'], true) ?: [];
        if ($plan && str_contains((string) $plan['metrics_text'], '分数') && !in_array('score', $cols, true)) {
            throw new PaperException('VALIDATION', '缺少关键列 score');
        }
        if (!in_array($chart, ['bar', 'line', 'box', 'scatter'], true)) {
            $chart = 'bar';
        }
        $this->charge($userId, $msId, 'sandbox', function () use ($msId, $file, $chart, $cols) {
            $stats = $this->sandboxStats($file, $cols, $chart);
            $id = (int) Db::name('mvp_sandbox_runs')->insertGetId([
                'manuscript_id' => $msId, 'data_file_id' => $file['id'], 'chart' => $chart,
                'stats_json' => json_encode($stats, JSON_UNESCAPED_UNICODE),
                'table_uri' => 'storage/mvp/table-' . $msId . '.json',
                'figure_uri' => 'storage/mvp/figure-' . $msId . '.txt',
                'created_at' => $this->now(),
            ]);
            Db::name('mvp_sections')->where('manuscript_id', $msId)->where('section_key', 'result')->update([
                'placeholder' => 0, 'updated_at' => $this->now(),
            ]);
            return ['run_id' => $id];
        });
    }

    public function generateClaims(int $userId, int $msId): void
    {
        $ms = $this->manuscript($userId, $msId);
        $row = Db::name('mvp_matrix_rows')->where('manuscript_id', $msId)->order('id')->find();
        if (!$row) {
            throw new PaperException('VALIDATION', '请先生成精读矩阵');
        }
        $run = Db::name('mvp_sandbox_runs')->where('manuscript_id', $msId)->order('id desc')->find();
        $this->charge($userId, $msId, 'claims', function () use ($msId, $row, $run) {
            Db::name('mvp_claims')->where('manuscript_id', $msId)->delete();
            foreach (MockEngine::claims((int) $row['id'], $run ? (int) $run['id'] : null) as $i => $c) {
                $c['manuscript_id'] = $msId;
                $c['sort'] = $i;
                Db::name('mvp_claims')->insert($c);
            }
            return ['ok' => 1];
        });
    }

    public function saveClaims(int $userId, int $msId, array $rows): void
    {
        $ms = $this->manuscript($userId, $msId);
        if ($ms['claims_confirmed_at']) {
            throw new PaperException('VALIDATION', '论点已确认，不能整表替换');
        }
        foreach ($rows as $c) {
            if (!in_array($c['status'], ['supported', 'partial', 'rejected', 'missing'], true)) {
                throw new PaperException('VALIDATION', '论点状态不合法');
            }
            if (empty($c['matrix_row_id']) && empty($c['sandbox_run_id'])) {
                throw new PaperException('VALIDATION', '每条论点至少绑定一条证据');
            }
        }
        Db::name('mvp_claims')->where('manuscript_id', $msId)->delete();
        foreach ($rows as $i => $c) {
            Db::name('mvp_claims')->insert([
                'manuscript_id' => $msId, 'code' => $c['code'] ?: ('C' . ($i + 1)), 'title' => $c['title'],
                'status' => $c['status'], 'matrix_row_id' => $c['matrix_row_id'] ?: null,
                'sandbox_run_id' => $c['sandbox_run_id'] ?: null, 'sort' => $i,
            ]);
        }
    }

    public function confirmClaims(int $userId, int $msId): void
    {
        $this->manuscript($userId, $msId);
        Db::name('mvp_manuscripts')->where('id', $msId)->update(['claims_confirmed_at' => $this->now()]);
    }

    public function saveSection(int $userId, int $msId, string $key, string $body): void
    {
        $this->manuscript($userId, $msId);
        $sec = Db::name('mvp_sections')->where('manuscript_id', $msId)->where('section_key', $key)->find();
        if (!$sec) {
            throw new PaperException('NOT_FOUND', '章节不存在');
        }
        if ((int) $sec['placeholder'] === 1) {
            throw new PaperException('VALIDATION', '结果章待补，不能写入数字');
        }
        $rejected = Db::name('mvp_claims')->where('manuscript_id', $msId)->where('status', 'rejected')->column('title');
        foreach ($rejected as $title) {
            if ($title !== '' && str_contains($body, (string) $title)) {
                throw new PaperException('VALIDATION', '不能引用已被推翻的论点：' . $title);
            }
        }
        Db::name('mvp_sections')->where('id', $sec['id'])->update(['body_md' => $body, 'updated_at' => $this->now()]);
    }

    public function generateSection(int $userId, int $msId, string $key): void
    {
        $ms = $this->manuscript($userId, $msId);
        $sec = Db::name('mvp_sections')->where('manuscript_id', $msId)->where('section_key', $key)->find();
        if (!$sec || (int) $sec['placeholder'] === 1) {
            throw new PaperException('VALIDATION', '该章不可生成');
        }
        $item = $this->versionItemId($ms) ?: 0;
        $this->charge($userId, $msId, 'write_section', function () use ($sec, $key, $item, $ms, $msId) {
            return $this->fillSectionMock($sec, $key, $item, $ms, $msId);
        });
    }

    /** @return array<string, int|string> */
    private function fillSectionMock(array $sec, string $key, int $item, array $ms, int $msId, bool $ignoreLocks = false): array
    {
        $locks = Db::name('mvp_section_locks')->where('section_id', $sec['id'])->where('locked', 1)->count();
        if ($locks && !$ignoreLocks) {
            return ['skipped_locks' => $locks];
        }
        $run = Db::name('mvp_sandbox_runs')->where('manuscript_id', $msId)->order('id desc')->find();
        $stats = $run ? json_decode((string) $run['stats_json'], true) : null;
        if (!is_array($stats)) {
            $stats = null;
        }
        Db::name('mvp_sections')->where('id', $sec['id'])->update([
            'body_md' => MockEngine::section($key, $item, ['title' => (string) $ms['title']], $stats),
            'updated_at' => $this->now(),
        ]);

        return ['ok' => 1, 'section_key' => $key];
    }

    public function lockSpan(int $userId, int $msId, string $key, string $span, bool $locked): void
    {
        $this->manuscript($userId, $msId);
        $sec = Db::name('mvp_sections')->where('manuscript_id', $msId)->where('section_key', $key)->find();
        if (!$sec) {
            throw new PaperException('NOT_FOUND', '章节不存在');
        }
        $row = Db::name('mvp_section_locks')->where('section_id', $sec['id'])->where('span_id', $span)->find();
        if ($row) {
            Db::name('mvp_section_locks')->where('id', $row['id'])->update(['locked' => $locked ? 1 : 0]);
        } else {
            Db::name('mvp_section_locks')->insert(['section_id' => $sec['id'], 'span_id' => $span, 'locked' => $locked ? 1 : 0]);
        }
    }

    public function diff(int $userId, int $msId, string $key, string $instruction): int
    {
        $this->manuscript($userId, $msId);
        $sec = Db::name('mvp_sections')->where('manuscript_id', $msId)->where('section_key', $key)->find();
        if (!$sec) {
            throw new PaperException('NOT_FOUND', '章节不存在');
        }
        return (int) $this->charge($userId, $msId, 'revise', function () use ($msId, $key, $instruction, $sec) {
            $id = (int) Db::name('mvp_diffs')->insertGetId([
                'manuscript_id' => $msId, 'section_key' => $key, 'instruction' => mb_substr($instruction, 0, 1000),
                'before_md' => $sec['body_md'], 'after_md' => $sec['body_md'] . "\n\n（修改：" . $instruction . "）",
                'resolution' => 'open', 'created_at' => $this->now(),
            ]);
            return ['diff_id' => $id];
        })['diff_id'];
    }

    public function resolveDiff(int $userId, int $msId, int $diffId, string $how): void
    {
        $this->manuscript($userId, $msId);
        $diff = Db::name('mvp_diffs')->where('id', $diffId)->where('manuscript_id', $msId)->find();
        if (!$diff) {
            throw new PaperException('NOT_FOUND', 'Diff 不存在');
        }
        if ($how === 'accept') {
            $this->saveSection($userId, $msId, (string) $diff['section_key'], (string) $diff['after_md']);
            Db::name('mvp_diffs')->where('id', $diffId)->update(['resolution' => 'accept']);
        } else {
            Db::name('mvp_diffs')->where('id', $diffId)->update(['resolution' => 'reject']);
        }
    }

    public function saveTerms(int $userId, int $msId, array $pairs): void
    {
        $this->manuscript($userId, $msId);
        Db::name('mvp_terms')->where('manuscript_id', $msId)->delete();
        foreach ($pairs as $p) {
            if (($p['zh'] ?? '') === '' && ($p['en'] ?? '') === '') {
                continue;
            }
            Db::name('mvp_terms')->insert(['manuscript_id' => $msId, 'term_zh' => $p['zh'], 'term_en' => $p['en']]);
        }
    }

    public function verify(int $userId, int $msId, string $sectionKey = ''): int
    {
        $ms = $this->manuscript($userId, $msId);
        return (int) $this->charge($userId, $msId, 'verify', function () use ($ms, $sectionKey) {
            $issues = $this->computeIssues($ms, $sectionKey);
            $rid = (int) Db::name('mvp_verify_reports')->insertGetId([
                'manuscript_id' => $ms['id'], 'section_key' => $sectionKey, 'verify_mode' => 'L1',
                'writer_model' => $this->routeName('writer'), 'verifier_model' => $this->routeName('verifier'),
                'created_at' => $this->now(),
            ]);
            foreach ($issues as $issue) {
                $issue['report_id'] = $rid;
                $issue['manuscript_id'] = $ms['id'];
                Db::name('mvp_verify_issues')->insert($issue);
            }
            return ['report_id' => $rid, 'count' => count($issues)];
        })['report_id'];
    }

    public function computeIssues(array $ms, string $onlySection): array
    {
        $issues = [];
        $allowed = [];
        if ($ms['literature_version_id']) {
            $allowed = array_map('intval', Db::name('mvp_literature_version_items')->where('version_id', $ms['literature_version_id'])->column('item_id'));
        }
        $sections = Db::name('mvp_sections')->where('manuscript_id', $ms['id'])->select()->toArray();
        $rejected = Db::name('mvp_claims')->where('manuscript_id', $ms['id'])->where('status', 'rejected')->column('title');
        $run = Db::name('mvp_sandbox_runs')->where('manuscript_id', $ms['id'])->order('id desc')->find();
        $stats = $run ? json_decode((string) $run['stats_json'], true) : [];
        $mean = isset($stats['mean']) ? (string) $stats['mean'] : '';
        foreach ($sections as $sec) {
            if ($onlySection !== '' && $sec['section_key'] !== $onlySection) {
                continue;
            }
            $body = (string) $sec['body_md'];
            if (preg_match_all('/\[(\d+)\]/', $body, $m)) {
                foreach ($m[1] as $id) {
                    if (!in_array((int) $id, $allowed, true)) {
                        $issues[] = $this->issue($sec['section_key'], 'block', 'missing_ref', '引用不在当前文献版本', '[' . $id . ']');
                    }
                }
            }
            if (str_contains($body, '首次')) {
                $excerpt = (string) (Db::name('mvp_matrix_rows')->where('manuscript_id', $ms['id'])->value('excerpt') ?? '');
                if (!str_contains($excerpt, '首次')) {
                    $issues[] = $this->issue($sec['section_key'], 'warn', 'overclaim', '说法超出原文摘录', '首次');
                }
            }
            foreach ($rejected as $title) {
                if ($title !== '' && str_contains($body, (string) $title)) {
                    $issues[] = $this->issue($sec['section_key'], 'block', 'rejected_claim', '使用了被推翻的论点', (string) $title);
                }
            }
            if ($sec['section_key'] === 'result' && $mean !== '' && preg_match_all('/\d+/', $body, $nums)) {
                $ok = ['20', '3', '5'];
                if ($mean !== '') {
                    $ok[] = explode('.', $mean)[0];
                }
                foreach ($nums[0] as $n) {
                    if (!in_array($n, $ok, true)) {
                        $issues[] = $this->issue('result', 'block', 'number', '结果数字不在本次统计中', $n);
                        break;
                    }
                }
            }
        }
        $rules = $this->activeRules($ms);
        $joined = implode("\n", array_column($sections, 'body_md'));
        foreach ($rules as $rule) {
            $spec = json_decode((string) $rule['rule_json'], true) ?: [];
            $sev = (int) $rule['block_export'] === 1 ? 'block' : 'warn';
            if (($spec['type'] ?? '') === 'max_length') {
                $len = $ms['writing_lang'] === 'en' ? str_word_count($joined) : mb_strlen($joined);
                $max = $ms['writing_lang'] === 'en' ? (int) $spec['en_words'] : (int) $spec['zh_chars'];
                if ($max > 0 && $len > $max) {
                    $issues[] = $this->issue('', $sev, 'checklist', '超过篇幅上限', (string) $len);
                }
            }
            if (($spec['type'] ?? '') === 'min_sections') {
                $have = array_column($sections, 'section_key');
                foreach ($spec['section_keys'] as $need) {
                    if (!in_array($need, $have, true)) {
                        $issues[] = $this->issue('', $sev, 'checklist', '缺少章节 ' . $need, $need);
                    }
                }
            }
        }
        return $issues;
    }

    private function issue(string $section, string $sev, string $type, string $msg, string $quote): array
    {
        return [
            'section_key' => $section, 'severity' => $sev, 'issue_type' => $type,
            'message' => $msg, 'quote' => mb_substr($quote, 0, 500), 'resolution' => 'open', 'waive_reason' => '',
        ];
    }

    private function activeRules(array $ms): array
    {
        $rules = [];
        if ($ms['requirement_snapshot_id']) {
            $rules = Db::name('mvp_requirement_snapshot_items')->where('snapshot_id', $ms['requirement_snapshot_id'])->select()->toArray();
        }
        $extra = Db::name('mvp_guideline_items')->alias('i')
            ->join('mvp_guideline_files f', 'f.id=i.file_id')
            ->where('i.manuscript_id', $ms['id'])->where('i.accepted', 1)->whereNotNull('f.confirmed_at')
            ->field('i.*')->select()->toArray();
        return array_merge($rules, $extra);
    }

    public function waive(int $userId, int $msId, int $issueId, string $reason): void
    {
        $this->manuscript($userId, $msId);
        if (trim($reason) === '') {
            throw new PaperException('VALIDATION', '请填写本人负责的理由');
        }
        $n = Db::name('mvp_verify_issues')->where('id', $issueId)->where('manuscript_id', $msId)->update([
            'resolution' => 'waived', 'waive_reason' => $reason,
        ]);
        if (!$n) {
            throw new PaperException('NOT_FOUND', '问题不存在');
        }
    }

    public function export(int $userId, int $msId, array $formats): array
    {
        $ms = $this->manuscript($userId, $msId);
        $snap = $this->snapshot((int) $ms['pack_snapshot_id']);
        $scene = $snap['scenes'][$ms['scene_key']];
        $report = Db::name('mvp_verify_reports')->where('manuscript_id', $msId)->order('id desc')->find();
        $openBlocks = 0;
        if ($report) {
            $openBlocks = (int) Db::name('mvp_verify_issues')->where('report_id', $report['id'])->where('severity', 'block')->where('resolution', 'open')->count();
        }
        $blocked = !empty($scene['export_block']) && $openBlocks > 0;
        $gate = $blocked ? 'blocked' : 'passed';
        $sections = Db::name('mvp_sections')->where('manuscript_id', $msId)->select()->toArray();
        $items = [];
        if ($ms['literature_version_id']) {
            $items = Db::name('mvp_literature_version_items')->alias('v')
                ->join('mvp_literature_items i', 'i.id=v.item_id')->where('v.version_id', $ms['literature_version_id'])->field('i.*')->select()->toArray();
        }
        $bib = '';
        foreach ($items as $item) {
            $key = 'ref' . $item['id'];
            $bib .= "@article{{$key},\n  title={{$item['title']}},\n  author={{$item['authors']}},\n  year={{$item['year']}},\n  doi={{$item['doi']}}\n}}\n";
        }
        $runs = Db::name('mvp_step_runs')->where('manuscript_id', $msId)->where('status', 'succeeded')->select()->toArray();
        $body = MockEngine::buildExportMarkdown($ms, $sections, $items, $blocked, $runs, in_array('bibtex', $formats, true) ? $bib : '');
        $dir = dirname(__DIR__, 5) . '/storage/mvp';
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        $base = $dir . '/export-' . $msId . '-' . time();
        file_put_contents($base . '.md', $body);
        file_put_contents($base . '.bib', $bib);
        if (in_array('docx', $formats, true) || in_array('latex', $formats, true)) {
            file_put_contents($base . '.docx.md', $body);
            file_put_contents($base . '.tex.md', $body);
        }
        $rel = 'storage/mvp/' . basename($base) . '.md';
        $id = (int) Db::name('mvp_exports')->insertGetId([
            'manuscript_id' => $msId, 'formats_json' => json_encode(array_values($formats)),
            'gate_status' => $gate, 'file_uri' => $rel, 'created_at' => $this->now(),
        ]);
        Db::name('mvp_step_runs')->insert([
            'manuscript_id' => $msId, 'user_id' => $userId, 'step_key' => 'export', 'engine' => 'mock',
            'status' => 'succeeded', 'model_name' => '', 'result_json' => json_encode(['export_id' => $id, 'gate_status' => $gate]),
            'created_at' => $this->now(), 'finished_at' => $this->now(),
        ]);
        Db::name('mvp_manuscripts')->where('id', $msId)->update(['status' => 'exported', 'updated_at' => $this->now()]);
        return ['id' => $id, 'gate_status' => $gate, 'file_uri' => $rel, 'abs' => $base . '.md'];
    }

    public function uploadGuideline(int $userId, int $msId, string $uri): void
    {
        $this->manuscript($userId, $msId);
        $this->charge($userId, $msId, 'guideline', function () use ($msId, $uri) {
            $fid = (int) Db::name('mvp_guideline_files')->insertGetId([
                'manuscript_id' => $msId, 'file_uri' => $uri, 'created_at' => $this->now(),
            ]);
            foreach (MockEngine::guidelineItems() as $item) {
                Db::name('mvp_guideline_items')->insert([
                    'file_id' => $fid, 'manuscript_id' => $msId, 'item_key' => $item['item_key'],
                    'title' => $item['title'], 'rule_json' => json_encode($item['rule_json'], JSON_UNESCAPED_UNICODE),
                    'block_export' => $item['block_export'], 'accepted' => 0,
                ]);
            }
            return ['file_id' => $fid];
        });
    }

    public function confirmGuideline(int $userId, int $msId, array $ids): void
    {
        $this->manuscript($userId, $msId);
        Db::name('mvp_guideline_items')->where('manuscript_id', $msId)->update(['accepted' => 0]);
        if ($ids) {
            Db::name('mvp_guideline_items')->where('manuscript_id', $msId)->whereIn('id', $ids)->update(['accepted' => 1]);
        }
        Db::name('mvp_guideline_files')->where('manuscript_id', $msId)->update(['confirmed_at' => $this->now()]);
    }

    public function wizard(int $userId, int $msId, string $step): void
    {
        $ms = $this->manuscript($userId, $msId);
        $snap = $this->snapshot((int) $ms['pack_snapshot_id']);
        $steps = $this->stepsFor($snap, (string) $ms['scene_key'], (bool) $ms['has_data']);
        if (!in_array($step, $steps, true)) {
            throw new PaperException('VALIDATION', '向导步骤不存在');
        }
        Db::name('mvp_wizard_sessions')->where('manuscript_id', $msId)->update(['step_key' => $step, 'updated_at' => $this->now()]);
    }

    public function confirmWizard(int $userId, int $msId): void
    {
        $ms = $this->manuscript($userId, $msId);
        $sess = Db::name('mvp_wizard_sessions')->where('manuscript_id', $msId)->find();
        $snap = $this->snapshot((int) $ms['pack_snapshot_id']);
        $steps = $this->stepsFor($snap, (string) $ms['scene_key'], (bool) $ms['has_data']);
        $confirmed = json_decode((string) $sess['confirmed_json'], true) ?: [];
        $confirmed[$sess['step_key']] = $this->now();
        $idx = array_search($sess['step_key'], $steps, true);
        $next = $steps[min($idx + 1, count($steps) - 1)];
        Db::name('mvp_wizard_sessions')->where('manuscript_id', $msId)->update([
            'step_key' => $next, 'confirmed_json' => json_encode($confirmed), 'updated_at' => $this->now(),
        ]);
    }

    /** 一条龙演示：填充当前向导步；不扣额度（wizard_demo）。 */
    public function wizardMockStep(int $userId, int $msId, bool $advance = false): string
    {
        $ms = $this->manuscript($userId, $msId);
        $sess = Db::name('mvp_wizard_sessions')->where('manuscript_id', $msId)->find();
        if (!$sess) {
            throw new PaperException('VALIDATION', '向导未初始化');
        }
        $snap = $this->snapshot((int) $ms['pack_snapshot_id']);
        $msg = $this->runWizardMockForStep($userId, $msId, $ms, $snap, (string) $sess['step_key']);
        if ($advance) {
            $this->confirmWizard($userId, $msId);
        }

        return $msg;
    }

    /** 从当前步起自动 Mock 到导出并生成文稿文件。 */
    public function wizardMockThrough(int $userId, int $msId): string
    {
        $parts = [];
        $guard = 16;
        while ($guard-- > 0) {
            $sess = Db::name('mvp_wizard_sessions')->where('manuscript_id', $msId)->find();
            if (!$sess) {
                break;
            }
            $step = (string) $sess['step_key'];
            $parts[] = $this->wizardMockStep($userId, $msId, $step !== 'export');
            if ($step === 'export') {
                break;
            }
        }

        return $parts === [] ? '向导已完成' : implode(' → ', $parts);
    }

    private function runWizardMockForStep(int $userId, int $msId, array $ms, array $snap, string $step): string
    {
        $sources = $snap['sources'] ?? ['arxiv', 'openalex'];
        $query = mb_substr((string) $ms['title'], 0, 80) ?: 'agent';

        return match ($step) {
            'intake' => $this->wizardMockIntake($msId, $ms),
            'guideline' => $this->wizardMockGuideline($userId, $msId),
            'literature' => $this->wizardMockLiterature($userId, $msId, $ms, $sources, $query),
            'matrix' => $this->wizardMockMatrix($userId, $msId, $ms),
            'topic' => $this->wizardMockTopic($userId, $msId, $ms),
            'review' => $this->wizardMockReview($userId, $msId, $ms),
            'plan' => $this->wizardMockPlan($userId, $msId, $ms),
            'data' => $this->wizardMockData($userId, $msId, $ms, $snap),
            'claims' => $this->wizardMockClaims($userId, $msId, $ms),
            'write' => $this->wizardMockWrite($userId, $msId, $ms),
            'verify' => $this->wizardMockVerify($userId, $msId),
            'export' => $this->wizardMockExport($userId, $msId),
            default => throw new PaperException('VALIDATION', '未知向导步骤'),
        };
    }

    private function wizardMockIntake(int $msId, array $ms): string
    {
        if (trim((string) $ms['title']) === '') {
            Db::name('mvp_manuscripts')->where('id', $msId)->update([
                'title' => '一条龙 Mock 演示稿', 'updated_at' => $this->now(),
            ]);
        }

        return '已确认题目与属性';
    }

    private function wizardMockGuideline(int $userId, int $msId): string
    {
        if (!Db::name('mvp_guideline_items')->where('manuscript_id', $msId)->find()) {
            $this->charge($userId, $msId, 'guideline', function () use ($msId) {
                $fid = (int) Db::name('mvp_guideline_files')->insertGetId([
                    'manuscript_id' => $msId, 'file_uri' => 'storage/mvp/wizard-mock-guide.pdf', 'created_at' => $this->now(),
                ]);
                foreach (MockEngine::guidelineItems() as $item) {
                    Db::name('mvp_guideline_items')->insert([
                        'file_id' => $fid, 'manuscript_id' => $msId, 'item_key' => $item['item_key'],
                        'title' => $item['title'], 'rule_json' => json_encode($item['rule_json'], JSON_UNESCAPED_UNICODE),
                        'block_export' => $item['block_export'], 'accepted' => 0,
                    ]);
                }

                return ['file_id' => $fid];
            }, true);
        }
        $ids = Db::name('mvp_guideline_items')->where('manuscript_id', $msId)->column('id');
        $this->confirmGuideline($userId, $msId, array_map('intval', $ids));

        return '已解析并确认规范清单';
    }

    private function wizardMockLiterature(int $userId, int $msId, array $ms, array $sources, string $query): string
    {
        if (!$ms['literature_version_id']) {
            if (!Db::name('mvp_literature_hits')->where('manuscript_id', $msId)->find()) {
                $this->searchWizardDemo($userId, $msId, $query, $sources);
            }
            foreach (Db::name('mvp_literature_hits')->where('manuscript_id', $msId)->whereNull('included_item_id')->limit(4)->column('id') as $hitId) {
                $this->includeHit($userId, $msId, (int) $hitId);
            }
            $this->freeze($userId, $msId);
        }

        return '已检索、纳入文献并锁定版本';
    }

    private function wizardMockMatrix(int $userId, int $msId, array $ms): string
    {
        $ms = $this->manuscript($userId, $msId);
        if (!$ms['literature_version_id']) {
            throw new PaperException('VALIDATION', '请先完成文献步骤');
        }
        if (!Db::name('mvp_matrix_rows')->where('manuscript_id', $msId)->find()) {
            $this->generateMatrixWizardDemo($userId, $msId, $ms);
        }

        return '已生成精读矩阵';
    }

    private function wizardMockTopic(int $userId, int $msId, array $ms): string
    {
        if (!Db::name('mvp_topic_options')->where('manuscript_id', $msId)->find()) {
            $this->generateTopicWizardDemo($userId, $msId, $ms);
        }
        $opt = Db::name('mvp_topic_options')->where('manuscript_id', $msId)->order('id')->find();
        if ($opt) {
            $this->selectTopic($userId, $msId, (int) $opt['id'], (string) $opt['title']);
        }

        return '已生成备选题目并选定';
    }

    private function wizardMockReview(int $userId, int $msId, array $ms): string
    {
        $ms = $this->manuscript($userId, $msId);
        if (!Db::name('mvp_reviews')->where('manuscript_id', $msId)->value('body_md')) {
            $this->generateReviewWizardDemo($userId, $msId, $ms);
        }
        $rev = Db::name('mvp_reviews')->where('manuscript_id', $msId)->find();
        if ($rev && empty($rev['confirmed_at'])) {
            $this->confirmReview($userId, $msId);
        }

        return '已生成并确认综述';
    }

    private function wizardMockPlan(int $userId, int $msId, array $ms): string
    {
        if (!Db::name('mvp_plans')->where('manuscript_id', $msId)->find()) {
            $this->generatePlanWizardDemo($userId, $msId, $ms);
        }
        $ms = $this->manuscript($userId, $msId);
        if (empty($ms['plan_frozen_at'])) {
            $this->confirmPlan($userId, $msId);
        }

        return '已生成并冻结方案';
    }

    private function wizardMockData(int $userId, int $msId, array $ms, array $snap): string
    {
        if (($snap['sandbox_mode'] ?? 'off') !== 'on' || !(int) $ms['has_data']) {
            return '本稿未开放数据步，已跳过';
        }
        if (!Db::name('mvp_data_files')->where('manuscript_id', $msId)->find()) {
            $dir = dirname(__DIR__, 5) . '/storage/mvp';
            if (!is_dir($dir)) {
                mkdir($dir, 0777, true);
            }
            $rel = 'storage/mvp/wizard-demo-' . $msId . '.csv';
            file_put_contents(dirname(__DIR__, 5) . '/' . $rel, DemoSandbox::csv());
            $this->uploadData($userId, $msId, $rel, DemoSandbox::csv());
        }
        if (!Db::name('mvp_sandbox_runs')->where('manuscript_id', $msId)->find()) {
            $this->sandboxWizardDemo($userId, $msId, 'bar');
        }

        return '已上传演示数据并运行沙箱统计';
    }

    private function wizardMockClaims(int $userId, int $msId, array $ms): string
    {
        if (!Db::name('mvp_claims')->where('manuscript_id', $msId)->find()) {
            $this->generateClaimsWizardDemo($userId, $msId, $ms);
        }
        $ms = $this->manuscript($userId, $msId);
        if (empty($ms['claims_confirmed_at'])) {
            $this->confirmClaims($userId, $msId);
        }

        return '已生成并确认论点账本';
    }

    private function wizardMockWrite(int $userId, int $msId, array $ms): string
    {
        $ms = $this->manuscript($userId, $msId);
        $item = $this->versionItemId($ms) ?: 0;
        $filled = 0;
        foreach (Db::name('mvp_sections')->where('manuscript_id', $msId)->select()->toArray() as $sec) {
            if ((int) $sec['placeholder'] === 1) {
                continue;
            }
            $this->charge($userId, $msId, 'write_section', function () use ($sec, $ms, $msId, $item) {
                return $this->fillSectionMock($sec, (string) $sec['section_key'], $item, $ms, $msId, true);
            }, true);
            $filled++;
        }

        return '已 Mock 生成 ' . $filled . ' 个章节';
    }

    private function wizardMockVerify(int $userId, int $msId): string
    {
        $this->charge($userId, $msId, 'verify', function () use ($userId, $msId) {
            $ms = $this->manuscript($userId, $msId);
            $issues = $this->computeIssues($ms, '');
            $rid = (int) Db::name('mvp_verify_reports')->insertGetId([
                'manuscript_id' => $msId, 'section_key' => '', 'verify_mode' => 'L1',
                'writer_model' => $this->routeName('writer'), 'verifier_model' => $this->routeName('verifier'),
                'created_at' => $this->now(),
            ]);
            foreach ($issues as $issue) {
                $issue['report_id'] = $rid;
                $issue['manuscript_id'] = $msId;
                Db::name('mvp_verify_issues')->insert($issue);
            }

            return ['report_id' => $rid, 'count' => count($issues)];
        }, true);

        return '已运行核对（演示）';
    }

    private function wizardMockExport(int $userId, int $msId): string
    {
        $out = $this->export($userId, $msId, ['md', 'bibtex']);

        return '已导出文稿（' . ($out['gate_status'] ?? '') . '）';
    }

    private function searchWizardDemo(int $userId, int $msId, string $q, array $sources): void
    {
        $this->charge($userId, $msId, 'literature_search', function () use ($msId, $q, $sources) {
            $sid = (int) Db::name('mvp_literature_searches')->insertGetId([
                'manuscript_id' => $msId, 'query_text' => mb_substr($q, 0, 500),
                'year_from' => 2020, 'year_to' => (int) date('Y'), 'sources_json' => json_encode($sources), 'created_at' => $this->now(),
            ]);
            foreach (MockEngine::searchHits($sources, $q) as $hit) {
                $hit['search_id'] = $sid;
                $hit['manuscript_id'] = $msId;
                Db::name('mvp_literature_hits')->insert($hit);
            }

            return ['search_id' => $sid, 'count' => 8];
        }, true);
    }

    private function generateMatrixWizardDemo(int $userId, int $msId, array $ms): void
    {
        $this->charge($userId, $msId, 'matrix', function () use ($ms) {
            $vid = (int) $ms['literature_version_id'];
            $items = Db::name('mvp_literature_version_items')->alias('v')
                ->join('mvp_literature_items i', 'i.id=v.item_id')->where('v.version_id', $vid)->field('i.*')->select()->toArray();
            foreach ($items as $item) {
                $cell = MockEngine::matrixCell((string) $item['title']);
                $cell['manuscript_id'] = $ms['id'];
                $cell['version_id'] = $vid;
                $cell['item_id'] = $item['id'];
                Db::name('mvp_matrix_rows')->insert($cell);
            }

            return ['version_id' => $vid];
        }, true);
    }

    private function generateTopicWizardDemo(int $userId, int $msId, array $ms): void
    {
        $this->charge($userId, $msId, 'topic', function () use ($ms, $msId) {
            Db::name('mvp_topic_options')->where('manuscript_id', $msId)->delete();
            Db::name('mvp_topic_gaps')->where('manuscript_id', $msId)->delete();
            $base = MockEngine::shortTopicPublic((string) $ms['title']);
            foreach (["{$base}：对照实证路径", "{$base}：文献驱动路径", "{$base}：轻量工具链路径"] as $title) {
                Db::name('mvp_topic_options')->insert([
                    'manuscript_id' => $msId, 'title' => $title, 'note' => 'Mock 备选', 'created_at' => $this->now(),
                ]);
            }
            $item = $this->versionItemId($ms);
            if ($item) {
                Db::name('mvp_topic_gaps')->insert(['manuscript_id' => $msId, 'body' => '缺少跨班级复现样本', 'ref_item_id' => $item]);
                Db::name('mvp_topic_gaps')->insert(['manuscript_id' => $msId, 'body' => '英文语料覆盖不足', 'ref_item_id' => $item]);
            }

            return ['ok' => 1];
        }, true);
    }

    private function generateReviewWizardDemo(int $userId, int $msId, array $ms): void
    {
        $item = $this->versionItemId($ms);
        if (!$item) {
            throw new PaperException('VALIDATION', '请先锁定文献');
        }
        $this->charge($userId, $msId, 'review', function () use ($ms, $item) {
            $body = MockEngine::review($item, (string) $ms['title']);
            $exists = Db::name('mvp_reviews')->where('manuscript_id', $ms['id'])->find();
            if ($exists) {
                Db::name('mvp_reviews')->where('manuscript_id', $ms['id'])->update(['body_md' => $body, 'updated_at' => $this->now()]);
            } else {
                Db::name('mvp_reviews')->insert(['manuscript_id' => $ms['id'], 'body_md' => $body, 'updated_at' => $this->now()]);
            }

            return ['ok' => 1];
        }, true);
    }

    private function generatePlanWizardDemo(int $userId, int $msId, array $ms): void
    {
        $this->charge($userId, $msId, 'plan', function () use ($msId, $ms) {
            $plan = MockEngine::plan((string) $ms['title']);
            $plan['updated_at'] = $this->now();
            $exists = Db::name('mvp_plans')->where('manuscript_id', $msId)->find();
            if ($exists) {
                unset($plan['manuscript_id']);
                Db::name('mvp_plans')->where('manuscript_id', $msId)->update($plan);
            } else {
                $plan['manuscript_id'] = $msId;
                Db::name('mvp_plans')->insert($plan);
            }

            return ['ok' => 1];
        }, true);
    }

    private function sandboxWizardDemo(int $userId, int $msId, string $chart): void
    {
        $this->charge($userId, $msId, 'sandbox', function () use ($userId, $msId, $chart) {
            $ms = $this->manuscript($userId, $msId);
            $file = Db::name('mvp_data_files')->where('manuscript_id', $msId)->order('id desc')->find();
            $cols = json_decode((string) $file['columns_json'], true) ?: [];
            $stats = $this->sandboxStats($file, $cols, $chart);
            $id = (int) Db::name('mvp_sandbox_runs')->insertGetId([
                'manuscript_id' => $msId, 'data_file_id' => $file['id'], 'chart' => $chart,
                'stats_json' => json_encode($stats, JSON_UNESCAPED_UNICODE),
                'table_uri' => 'storage/mvp/table-' . $msId . '.json',
                'figure_uri' => 'storage/mvp/figure-' . $msId . '.txt',
                'created_at' => $this->now(),
            ]);
            Db::name('mvp_sections')->where('manuscript_id', $msId)->where('section_key', 'result')->update([
                'placeholder' => 0, 'updated_at' => $this->now(),
            ]);

            return ['run_id' => $id];
        }, true);
    }

    private function generateClaimsWizardDemo(int $userId, int $msId, array $ms): void
    {
        $row = Db::name('mvp_matrix_rows')->where('manuscript_id', $msId)->order('id')->find();
        if (!$row) {
            throw new PaperException('VALIDATION', '请先生成矩阵');
        }
        $run = Db::name('mvp_sandbox_runs')->where('manuscript_id', $msId)->order('id desc')->find();
        $this->charge($userId, $msId, 'claims', function () use ($msId, $row, $run) {
            Db::name('mvp_claims')->where('manuscript_id', $msId)->delete();
            foreach (MockEngine::claims((int) $row['id'], $run ? (int) $run['id'] : null) as $i => $c) {
                $c['manuscript_id'] = $msId;
                $c['sort'] = $i;
                Db::name('mvp_claims')->insert($c);
            }

            return ['ok' => 1];
        }, true);
    }

    /** @param list<string> $cols */
    private function sandboxStats(array $file, array $cols, string $chart): array
    {
        $preview = json_decode((string) ($file['preview_json'] ?? '[]'), true);
        if (!is_array($preview)) {
            $preview = [];
        }
        $scoreIdx = array_search('score', $cols, true);
        $groupIdx = array_search('group', $cols, true);
        $scores = [];
        $byGroup = [];
        foreach ($preview as $row) {
            if (!is_array($row) || $scoreIdx === false) {
                continue;
            }
            $raw = $row[$scoreIdx] ?? null;
            if ($raw === null || $raw === '' || !is_numeric($raw)) {
                continue;
            }
            $val = (float) $raw;
            $scores[] = $val;
            if ($groupIdx !== false) {
                $g = (string) ($row[$groupIdx] ?? 'unknown');
                $byGroup[$g][] = $val;
            }
        }
        $n = count($scores);
        $mean = $n > 0 ? round(array_sum($scores) / $n, 2) : 0.0;
        $sd = 0.0;
        if ($n > 1) {
            $var = 0.0;
            foreach ($scores as $s) {
                $var += ($s - $mean) ** 2;
            }
            $sd = round(sqrt($var / ($n - 1)), 2);
        }
        $out = ['n' => $n, 'score_mean' => $mean, 'score_sd' => $sd, 'chart' => $chart];
        if ($byGroup !== []) {
            $out['groups'] = [];
            foreach ($byGroup as $name => $vals) {
                $gn = count($vals);
                $out['groups'][$name] = [
                    'n' => $gn,
                    'mean' => $gn > 0 ? round(array_sum($vals) / $gn, 2) : 0.0,
                ];
            }
        }
        return $out;
    }
}
