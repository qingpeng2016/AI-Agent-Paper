<?php

declare(strict_types=1);

namespace app\aipaper\service;

/** 按 step_key 返回固定结构。不读 skills 目录，不访问模型。 */
final class MockEngine
{
    public const STEPS = [
        'intake', 'guideline', 'literature_search', 'literature_ingest', 'matrix', 'topic',
        'review', 'plan', 'sandbox', 'claims', 'write_section', 'revise', 'verify', 'export',
    ];

    public static function searchHits(array $sources): array
    {
        $sources = array_values($sources) ?: ['arxiv'];
        $hits = [];
        for ($i = 1; $i <= 8; $i++) {
            $src = $sources[($i - 1) % count($sources)];
            $hits[] = [
                'title' => 'Mock Paper ' . $i,
                'year' => 2020 + ($i % 5),
                'authors' => 'Ada Mock',
                'source_code' => $src,
                'doi' => '10.1000/mock.' . $i,
                'url' => 'https://example.test/mock-' . $i,
                'abstract_text' => 'Mock abstract ' . $i,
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
            'excerpt' => 'The study does not claim to be the first.',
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
        return [
            'question' => '研究问题：' . $title,
            'method' => '方法：对照实验',
            'data_text' => '样本：公开数据',
            'conclusion' => '结论：存在相关',
            'limitation' => '局限：样本有限',
            'excerpt' => 'The study does not claim to be the first.',
            'page_no' => 2,
        ];
    }

    public static function review(int $itemId): string
    {
        return "已有工作主要讨论相关关系。[{$itemId}]\n\n缺口在于缺少对照。";
    }

    public static function plan(): array
    {
        return [
            'question' => '变量之间是否相关？',
            'design_text' => '分组对照。',
            'metrics_text' => '核心指标：分数',
            'data_needs' => '需要列 score',
        ];
    }

    public static function claims(int $matrixId, ?int $runId): array
    {
        return [
            ['code' => 'C1', 'title' => '主效应存在', 'status' => 'supported', 'matrix_row_id' => $matrixId, 'sandbox_run_id' => $runId],
            ['code' => 'C2', 'title' => '部分指标改善', 'status' => 'partial', 'matrix_row_id' => $matrixId, 'sandbox_run_id' => null],
            ['code' => 'C3', 'title' => '阴性结果', 'status' => 'rejected', 'matrix_row_id' => $matrixId, 'sandbox_run_id' => null],
        ];
    }

    public static function section(string $key, int $itemId): string
    {
        return "## {$key}\n\n本节依据文献 [{$itemId}] 展开，不宣称首次。";
    }
}
