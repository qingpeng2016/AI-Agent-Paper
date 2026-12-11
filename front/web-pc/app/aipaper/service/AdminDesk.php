<?php

declare(strict_types=1);

namespace app\aipaper\service;

use think\facade\Db;

final class AdminDesk
{
    public function __construct(private readonly Paper $paper = new Paper())
    {
    }

    public function role(int $userId): string
    {
        $row = Db::name('mvp_admin_users')->where('user_id', $userId)->find();
        return $row['role'] ?? '';
    }

    public function requireRole(int $userId, array $roles): void
    {
        if (!in_array($this->role($userId), $roles, true)) {
            throw new PaperException('FORBIDDEN', '当前角色无权操作');
        }
    }

    public function savePack(int $adminId, array $in): int
    {
        $this->requireRole($adminId, ['editor', 'operator']);
        $now = $this->paper->now();
        $data = [
            'name_zh' => $in['name_zh'], 'name_en' => $in['name_en'],
            'source_codes' => json_encode(array_values($in['sources'])),
            'sandbox_mode' => $in['sandbox_mode'] === 'on' ? 'on' : 'off',
            'matrix_columns' => json_encode($this->columns($in), JSON_UNESCAPED_UNICODE),
            'blurb_zh' => mb_substr($in['blurb_zh'], 0, 500),
            'blurb_en' => mb_substr($in['blurb_en'], 0, 500),
            'degree_stages' => json_encode(array_values($in['degrees'])),
            'updated_at' => $now,
        ];
        if (!empty($in['id'])) {
            $pack = Db::name('mvp_discipline_packs')->where('id', $in['id'])->find();
            if (!$pack) {
                throw new PaperException('NOT_FOUND', '学科包不存在');
            }
            Db::name('mvp_discipline_packs')->where('id', $in['id'])->update($data);
            return (int) $in['id'];
        }
        if (!preg_match('/^[a-z0-9_]+$/', $in['code'])) {
            throw new PaperException('VALIDATION', 'code 只能是小写英文与下划线');
        }
        if (Db::name('mvp_discipline_packs')->where('code', $in['code'])->find()) {
            throw new PaperException('VALIDATION', '编码已存在');
        }
        $data['code'] = $in['code'];
        $data['status'] = 'draft';
        $data['created_at'] = $now;
        return (int) Db::name('mvp_discipline_packs')->insertGetId($data);
    }

    private function columns(array $in): array
    {
        $keys = ['question', 'method', 'data', 'conclusion', 'limitation'];
        $out = [];
        foreach ($keys as $k) {
            $out[] = ['key' => $k, 'label_zh' => $in['label_zh'][$k] ?? $k, 'label_en' => $in['label_en'][$k] ?? $k];
        }
        return $out;
    }

    public function saveScene(int $adminId, array $in): void
    {
        $this->requireRole($adminId, ['editor', 'operator']);
        $steps = array_values($in['steps']);
        foreach ($steps as $step) {
            if (!in_array($step, ['intake', 'guideline', 'literature', 'matrix', 'topic', 'review', 'plan', 'data', 'claims', 'write', 'verify', 'export'], true)) {
                throw new PaperException('VALIDATION', '非法步骤 ' . $step);
            }
        }
        $data = [
            'name_zh' => $in['name_zh'], 'name_en' => $in['name_en'],
            'steps_json' => json_encode($steps),
            'section_keys' => json_encode(array_values($in['sections'])),
            'confirm_steps' => json_encode(array_values($in['confirm'])),
            'export_block' => !empty($in['export_block']) ? 1 : 0,
            'default_target_words' => (int) $in['default_target_words'],
            'allow_has_data' => !empty($in['allow_has_data']) ? 1 : 0,
            'requirement_template_id' => $in['requirement_template_id'] ?: null,
        ];
        $old = Db::name('mvp_scene_templates')->where('pack_id', $in['pack_id'])->where('scene_key', $in['scene_key'])->find();
        if ($old) {
            Db::name('mvp_scene_templates')->where('id', $old['id'])->update($data);
        } else {
            $data['pack_id'] = $in['pack_id'];
            $data['scene_key'] = $in['scene_key'];
            Db::name('mvp_scene_templates')->insert($data);
        }
    }

    public function publishPack(int $adminId, int $packId): int
    {
        $this->requireRole($adminId, ['operator']);
        $pack = Db::name('mvp_discipline_packs')->where('id', $packId)->find();
        if (!$pack) {
            throw new PaperException('NOT_FOUND', '学科包不存在');
        }
        $scenes = Db::name('mvp_scene_templates')->where('pack_id', $packId)->select()->toArray();
        if (!$scenes) {
            throw new PaperException('VALIDATION', '至少要有一个场景');
        }
        $sources = json_decode((string) $pack['source_codes'], true) ?: [];
        if (!$sources) {
            throw new PaperException('VALIDATION', '至少要有一个文献源');
        }
        $sceneMap = [];
        foreach ($scenes as $scene) {
            $steps = json_decode((string) $scene['steps_json'], true) ?: [];
            if (!$steps) {
                throw new PaperException('VALIDATION', '场景步骤不能为空');
            }
            if (in_array('data', $steps, true) && $pack['sandbox_mode'] !== 'on') {
                throw new PaperException('VALIDATION', '含数据步时必须开启沙箱');
            }
            $reqSnap = null;
            if ($scene['requirement_template_id']) {
                $tpl = Db::name('mvp_requirement_templates')->where('id', $scene['requirement_template_id'])->find();
                $reqSnap = $tpl['current_snapshot_id'] ?? null;
                if (!$reqSnap) {
                    throw new PaperException('VALIDATION', '场景绑定的模板尚未发布');
                }
            }
            $sceneMap[$scene['scene_key']] = [
                'name_zh' => $scene['name_zh'], 'name_en' => $scene['name_en'], 'steps' => $steps,
                'section_keys' => json_decode((string) $scene['section_keys'], true),
                'confirm' => json_decode((string) $scene['confirm_steps'], true),
                'export_block' => (int) $scene['export_block'] === 1,
                'default_target_words' => (int) $scene['default_target_words'],
                'allow_has_data' => (int) $scene['allow_has_data'] === 1,
                'requirement_snapshot_id' => $reqSnap,
            ];
        }
        $ver = (int) Db::name('mvp_pack_snapshots')->where('pack_id', $packId)->max('version_no') + 1;
        $payload = [
            'code' => $pack['code'], 'name_zh' => $pack['name_zh'], 'name_en' => $pack['name_en'],
            'sources' => $sources, 'sandbox_mode' => $pack['sandbox_mode'],
            'blurb_zh' => $pack['blurb_zh'], 'blurb_en' => $pack['blurb_en'], 'scenes' => $sceneMap,
        ];
        $sid = (int) Db::name('mvp_pack_snapshots')->insertGetId([
            'pack_id' => $packId, 'version_no' => $ver, 'payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'created_by' => $adminId, 'created_at' => $this->paper->now(),
        ]);
        Db::name('mvp_discipline_packs')->where('id', $packId)->update([
            'status' => 'published', 'current_snapshot_id' => $sid, 'updated_at' => $this->paper->now(),
        ]);
        Db::name('mvp_publish_logs')->insert([
            'target_type' => 'pack', 'target_id' => $packId, 'snapshot_id' => $sid,
            'action' => 'publish', 'admin_id' => $adminId, 'created_at' => $this->paper->now(),
        ]);
        return $sid;
    }

    public function offlinePack(int $adminId, int $packId): void
    {
        $this->requireRole($adminId, ['operator']);
        Db::name('mvp_discipline_packs')->where('id', $packId)->update(['status' => 'offline', 'updated_at' => $this->paper->now()]);
        Db::name('mvp_publish_logs')->insert([
            'target_type' => 'pack', 'target_id' => $packId, 'snapshot_id' => 0,
            'action' => 'offline', 'admin_id' => $adminId, 'created_at' => $this->paper->now(),
        ]);
    }

    public function publishTemplate(int $adminId, int $tplId): int
    {
        $this->requireRole($adminId, ['operator']);
        $tpl = Db::name('mvp_requirement_templates')->where('id', $tplId)->find();
        if (!$tpl) {
            throw new PaperException('NOT_FOUND', '模板不存在');
        }
        $items = Db::name('mvp_requirement_items')->where('template_id', $tplId)->order('sort')->select()->toArray();
        if (!$items) {
            throw new PaperException('VALIDATION', '模板没有条目');
        }
        $ver = (int) Db::name('mvp_requirement_snapshots')->where('template_id', $tplId)->max('version_no') + 1;
        $sid = (int) Db::name('mvp_requirement_snapshots')->insertGetId([
            'template_id' => $tplId, 'version_no' => $ver, 'name_zh' => $tpl['name_zh'], 'name_en' => $tpl['name_en'],
            'created_by' => $adminId, 'created_at' => $this->paper->now(),
        ]);
        foreach ($items as $item) {
            Db::name('mvp_requirement_snapshot_items')->insert([
                'snapshot_id' => $sid, 'item_key' => $item['item_key'], 'title_zh' => $item['title_zh'],
                'title_en' => $item['title_en'], 'rule_json' => is_array($item['rule_json']) ? json_encode($item['rule_json'], JSON_UNESCAPED_UNICODE) : $item['rule_json'],
                'block_export' => $item['block_export'], 'sort' => $item['sort'],
            ]);
        }
        Db::name('mvp_requirement_templates')->where('id', $tplId)->update([
            'status' => 'published', 'current_snapshot_id' => $sid, 'updated_at' => $this->paper->now(),
        ]);
        return $sid;
    }

    public function saveRoute(int $adminId, string $key, array $in): void
    {
        $this->requireRole($adminId, ['operator']);
        if (!in_array($key, ['writer', 'verifier'], true)) {
            throw new PaperException('VALIDATION', '路由不存在');
        }
        $other = $key === 'writer' ? 'verifier' : 'writer';
        $otherRow = Db::name('mvp_model_routes')->where('route_key', $other)->find();
        if ($otherRow && $otherRow['model_name'] === $in['model_name']) {
            throw new PaperException('VALIDATION', '写作与核对必须异源');
        }
        Db::name('mvp_model_routes')->where('route_key', $key)->update([
            'display_name' => $in['display_name'], 'provider' => $in['provider'],
            'base_url' => $in['base_url'], 'model_name' => $in['model_name'], 'updated_at' => $this->paper->now(),
        ]);
    }

    public function summary(): array
    {
        $today = date('Y-m-d');
        return [
            'users_today' => (int) Db::name('mvp_user_profiles')->where('created_at', '>=', $today)->count(),
            'manuscripts' => (int) Db::name('mvp_manuscripts')->whereNull('deleted_at')->count(),
            'failed_runs' => (int) Db::name('mvp_step_runs')->where('status', 'failed')->where('created_at', '>=', date('Y-m-d H:i:s', time() - 86400))->count(),
            'zero_quota' => (int) Db::name('mvp_quota_accounts')->where('balance_runs', 0)->count(),
        ];
    }
}
