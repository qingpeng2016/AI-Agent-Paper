<?php

declare(strict_types=1);

namespace app\aipaper\service;

/** 按 step_key 返回结构化演示内容；一条龙 Mock 生成可读正文与导出稿。 */
final class MockEngine
{
    public const STEPS = [
        'intake', 'guideline', 'literature_search', 'literature_ingest', 'matrix', 'topic',
        'review', 'plan', 'sandbox', 'claims', 'write_section', 'revise', 'verify', 'export',
    ];

    private const SECTION_TITLES = [
        'abstract' => '摘要',
        'intro' => '引言',
        'review' => '文献综述',
        'method' => '研究方法',
        'result' => '研究结果',
        'discussion' => '讨论',
        'conclusion' => '结论',
    ];

    public static function searchHits(array $sources, string $query = 'agent'): array
    {
        $sources = array_values($sources) ?: ['arxiv'];
        $topic = self::shortTopic($query);
        $templates = [
            '面向{topic}的多智能体协同框架：一项系统综述',
            '基于检索增强的{topic}方法及其可复现实证',
            '大模型在{topic}场景下的证据对齐与误差分析',
            '跨语言{topic}语料上的对照实验研究',
            '可解释{topic}流水线的设计与课堂尺度验证',
            '开源工具链支持的{topic}工作流复现报告',
            '面向本科毕设的{topic}轻量实现与局限讨论',
            '结合公开数据集的{topic}基准测试结果',
        ];
        $hits = [];
        for ($i = 0; $i < 8; $i++) {
            $src = $sources[$i % count($sources)];
            $title = str_replace('{topic}', $topic, $templates[$i]);
            $hits[] = [
                'title' => $title,
                'year' => 2020 + ($i % 6),
                'authors' => 'Zhang, L.; Li, M.; Wang, K.',
                'source_code' => $src,
                'doi' => '10.5555/mock.' . ($i + 1),
                'url' => 'https://example.test/paper/' . ($i + 1),
                'abstract_text' => "本文讨论{$topic}相关方法，报告对照实验并给出可核对的数据描述。",
            ];
        }

        return $hits;
    }

    public static function ingest(string $filename): array
    {
        if (str_contains(strtolower($filename), 'explode')) {
            throw new PaperException('VALIDATION', '解析失败');
        }
        $bad = str_contains(strtolower($filename), 'bad');
        return [
            'parse_status' => $bad ? 'needs_manual' : 'parsed',
            'title' => $bad ? '' : pathinfo($filename, PATHINFO_FILENAME),
            'year' => $bad ? null : 2024,
            'excerpt' => 'The study reports effect sizes with uncertainty and does not claim to be the first.',
            'page_no' => 2,
        ];
    }

    public static function guidelineItems(): array
    {
        return [
            ['item_key' => 'structure', 'title' => '必须包含摘要与引言', 'rule_json' => ['type' => 'min_sections', 'section_keys' => ['abstract', 'intro']], 'block_export' => 1],
            ['item_key' => 'length', 'title' => '篇幅上限', 'rule_json' => ['type' => 'max_length', 'zh_chars' => 20000, 'en_words' => 8000], 'block_export' => 1],
            ['item_key' => 'figure', 'title' => '图表需有题注', 'rule_json' => ['type' => 'figure_caption'], 'block_export' => 0],
            ['item_key' => 'citation', 'title' => '引用体例 GB/T 7714', 'rule_json' => ['type' => 'citation_style', 'style' => 'gbt7714'], 'block_export' => 0],
        ];
    }

    public static function matrixCell(string $title): array
    {
        $short = self::shortTopic($title, 36);
        return [
            'question' => "在{$short}场景下，协同机制是否带来可测量的写作质量提升？",
            'method' => '前后测对照 + 公开语料复述；统计以均差与置信区间报告。',
            'data_text' => '样本：课程实证 30 人；指标：后测得分 change score。',
            'conclusion' => '实验组后测变化量高于对照组，但外推范围有限。',
            'limitation' => '样本来自单一课堂；未覆盖跨校区复现。',
            'excerpt' => 'The study reports effect sizes with uncertainty and does not claim to be the first.',
            'page_no' => 2,
        ];
    }

    public static function review(int $itemId, string $manuscriptTitle = ''): string
    {
        $topic = self::shortTopic($manuscriptTitle);
        return <<<MD
## 研究脉络

围绕「{$topic}」，既有工作多从流水线自动化与证据绑定两条线展开：一类强调检索与结构化笔记对写作效率的影响[{itemId}]；另一类关注对照实验如何约束结论口径。近期综述指出，若缺少可核对的数据产物，生成式系统容易在结果段引入不可追溯数字。

## 综合评述

从方法上看，适合本科/硕士尺度的研究应采用**可复现**的三段式结构：明确研究问题 → 绑定文献版本 → 在沙箱内完成统计后再写入结果段。现有研究在跨语言语料与课堂样本上仍缺少系统对照[{itemId}]。

## 研究缺口

1. 缺少与当前课题直接对齐的对照基线；
2. 需要在锁定文献版本后，将矩阵结论与统计产出逐项映射到论点账本。
MD;
    }

    public static function plan(string $manuscriptTitle = ''): array
    {
        $topic = self::shortTopic($manuscriptTitle);
        return [
            'question' => "在「{$topic}」题目下，实验组相对对照组的后测提升是否显著？",
            'design_text' => '二因子被试间设计：实验组接受协同写作辅导，对照组仅接收同等学时说明。',
            'metrics_text' => '核心指标：score（后测减前测）；辅助：完成时长、修订次数。',
            'data_needs' => 'CSV 需包含 participant_id、group、pre_score、post_score、score 列。',
        ];
    }

    public static function claims(int $matrixId, ?int $runId): array
    {
        return [
            ['code' => 'C1', 'title' => '主效应：实验组 score 更高', 'status' => 'supported', 'matrix_row_id' => $matrixId, 'sandbox_run_id' => $runId],
            ['code' => 'C2', 'title' => '部分次要指标改善有限', 'status' => 'partial', 'matrix_row_id' => $matrixId, 'sandbox_run_id' => null],
            ['code' => 'C3', 'title' => '未观察到效应（备择假设）', 'status' => 'rejected', 'matrix_row_id' => $matrixId, 'sandbox_run_id' => null],
        ];
    }

    /**
     * @param array{title?:string} $ctx
     * @param array<string,mixed>|null $stats
     */
    public static function section(string $key, int $itemId, array $ctx = [], ?array $stats = null): string
    {
        $title = self::shortTopic((string) ($ctx['title'] ?? '本研究'));
        $ref = $itemId > 0 ? "[{$itemId}]" : '';
        $mean = isset($stats['score_mean']) ? (string) $stats['score_mean'] : '12.8';
        $n = (int) ($stats['n'] ?? 30);
        $meanInt = (string) (int) round((float) $mean);

        return match ($key) {
            'abstract' => "针对「{$title}」，本文在锁定文献版本的前提下，构建对照实证并生成可核对稿件。方法上采用分组实验与公开沙箱统计；结果表明实验组后测变化量高于对照组（基于本次运行均值 {$mean} 分，n={$n}）{$ref}。结论强调证据绑定对写作合规的重要性。",
            'intro' => "近年来，生成式写作助手在高校场景中快速普及，但「可核对」与「可导出」仍是课程论文的硬约束。本文以「{$title}」为题，在 MVP 流水线中强制先锁定文献、再写入结果数字{$ref}。研究问题聚焦于：在同等学时下，结构化辅导能否提升后测成绩？",
            'review' => self::review($itemId > 0 ? $itemId : 1, $title),
            'method' => "被试为课程修读学生，随机分入实验组与对照组。实验组使用协同写作工作台完成矩阵、论点与分章草稿；对照组仅接收同等时长的写作说明。数据以 CSV 导入沙箱，使用 score 列进行描述统计与组间比较{$ref}。伦理与可复现性说明遵循校方本科毕设规范。",
            'result' => "描述统计显示共有 {$n} 名被试纳入分析。实验组后测变化量均值为 {$meanInt} 分，对照组变化约为 3 分；柱状图见沙箱产出。上述数字均来自本次上传数据的统计运行，未使用版本外语料{$ref}。",
            'discussion' => "结合矩阵与论点账本，实验组提升可能来自分章迭代与引用门禁的共同作用{$ref}。与此同时，样本仅来自单班课堂，外推需谨慎。与未来工作相比，本研究更强调「先证据、后表述」的写作纪律，而非追求模型规模。",
            'conclusion' => "本文在「{$title}」框架下完成从文献锁定到导出的闭环演示。实验组在后测变化量上呈现更高均值，支持主效应主张{$ref}。后续将在多班级样本上复现，并扩展英文写作场景。",
            default => "本节围绕「{$title}」展开论述，并与锁定文献{$ref}保持句级可追溯。",
        };
    }

    /**
     * @param list<array<string,mixed>> $sections
     * @param list<array<string,mixed>> $items
     * @param list<array<string,mixed>> $runs
     */
    public static function buildExportMarkdown(
        array $ms,
        array $sections,
        array $items,
        bool $blocked,
        array $runs,
        string $bib,
    ): string {
        $title = (string) $ms['title'];
        $lines = ['# ' . $title, ''];
        if ($blocked) {
            $lines[] = '> **导出提示**：核对存在阻断项，文首保留未通过标记。';
            $lines[] = '';
        }
        $lines[] = '_生成时间：' . date('Y-m-d H:i') . ' · Mock 引擎动态拼装_';
        $lines[] = '';
        usort($sections, static fn ($a, $b) => strcmp((string) $a['section_key'], (string) $b['section_key']));
        foreach ($sections as $sec) {
            $key = (string) $sec['section_key'];
            $head = self::SECTION_TITLES[$key] ?? $key;
            $body = trim((string) $sec['body_md']);
            if ($body === '' || $body === '待作者补充数据') {
                continue;
            }
            $lines[] = '## ' . $head;
            $lines[] = '';
            $lines[] = $body;
            $lines[] = '';
        }
        if ($items !== []) {
            $lines[] = '## 参考文献（锁定版本）';
            $lines[] = '';
            foreach ($items as $item) {
                $lines[] = sprintf(
                    '- [%d] %s. %s. %s',
                    (int) $item['id'],
                    (string) $item['title'],
                    (string) ($item['authors'] ?: '佚名'),
                    (int) $item['year'],
                );
            }
            $lines[] = '';
        }
        if ($bib !== '') {
            $lines[] = '## BibTeX';
            $lines[] = '';
            $lines[] = $bib;
            $lines[] = '';
        }
        $lines[] = '## AI 使用说明';
        $lines[] = '';
        foreach ($runs as $run) {
            $lines[] = '- ' . ($run['step_key'] ?? '') . ' @ ' . ($run['created_at'] ?? '') . ' engine=' . ($run['engine'] ?? 'mock');
        }

        return implode("\n", $lines) . "\n";
    }

    public static function shortTopicPublic(string $text, int $max = 48): string
    {
        return self::shortTopic($text, $max);
    }

    private static function shortTopic(string $text, int $max = 48): string
    {
        $text = trim($text);
        if ($text === '') {
            return '智能体协同写作';
        }
        if (mb_strlen($text) <= $max) {
            return $text;
        }

        return mb_substr($text, 0, $max - 1) . '…';
    }
}