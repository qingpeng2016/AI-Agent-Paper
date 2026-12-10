<?php

declare(strict_types=1);

namespace app\fizzpay\service;

use DomainException;

final class MerchantUserDirectory
{
    public const IMPORT_MAX_ROWS = 200;

    public const CSV_HEADERS = [
        'merchant_user_id',
        'name',
        'email',
        'phone',
        'document_type',
        'document_number',
        'address',
    ];
    public function __construct(private Team $team)
    {
    }

    /** @return array{rows: list<array<string, mixed>>, total: int, limit: int} */
    public function listing(int $shopId, string $query, int $page, bool $canReveal): array
    {
        $limit = 50;
        $page = max(1, $page);
        $offset = ($page - 1) * $limit;
        $q = trim($query);
        $where = 'WHERE shop_id=?';
        $args = [$shopId];
        if ($q !== '') {
            $where .= ' AND (merchant_user_id LIKE ? OR name LIKE ? OR email LIKE ?)';
            $like = '%' . $q . '%';
            $args = array_merge($args, [$like, $like, $like]);
        }
        $total = (int) ($this->team->one("SELECT COUNT(*) AS c FROM fizzpay_merchant_user $where", $args)['c'] ?? 0);
        $rows = $this->team->rows(
            "SELECT merchant_user_id, name, email, phone, document_type, document_number, address, created_at, updated_at
             FROM fizzpay_merchant_user $where ORDER BY id DESC LIMIT $limit OFFSET $offset",
            $args,
        );
        foreach ($rows as &$row) {
            $row['document_number'] = $this->formatDocument((string) $row['document_number'], $canReveal);
            $row['email'] = $this->formatEmail((string) $row['email'], $canReveal);
            $row['phone'] = $this->formatPhone((string) $row['phone'], $canReveal);
        }
        unset($row);

        return ['rows' => $rows, 'total' => $total, 'limit' => $limit];
    }

    /**
     * 运营后台：可按商户筛选（shopId=0 为全部）。
     *
     * @return array{rows: list<array<string, mixed>>, total: int, limit: int}
     */
    public function listingOperations(int $shopId, string $query, int $page, bool $canReveal): array
    {
        $limit = 50;
        $page = max(1, $page);
        $offset = ($page - 1) * $limit;
        $q = trim($query);
        $where = 'WHERE 1=1';
        $args = [];
        if ($shopId > 0) {
            $where .= ' AND m.shop_id=?';
            $args[] = $shopId;
        }
        if ($q !== '') {
            $where .= ' AND (m.merchant_user_id LIKE ? OR m.name LIKE ? OR m.email LIKE ? OR s.code LIKE ? OR s.name LIKE ?)';
            $like = '%' . $q . '%';
            $args = array_merge($args, [$like, $like, $like, $like, $like]);
        }
        $total = (int) ($this->team->one(
            "SELECT COUNT(*) AS c FROM fizzpay_merchant_user m JOIN team_shop s ON s.id=m.shop_id $where",
            $args,
        )['c'] ?? 0);
        $rows = $this->team->rows(
            "SELECT m.merchant_user_id, m.name, m.email, m.phone, m.document_type, m.document_number, m.address,
                    m.created_at, m.updated_at, s.name AS shop_name, s.code AS shop_code
             FROM fizzpay_merchant_user m
             JOIN team_shop s ON s.id=m.shop_id
             $where ORDER BY m.id DESC LIMIT $limit OFFSET $offset",
            $args,
        );
        foreach ($rows as &$row) {
            $row['document_number'] = $this->formatDocument((string) $row['document_number'], $canReveal);
            $row['email'] = $this->formatEmail((string) $row['email'], $canReveal);
            $row['phone'] = $this->formatPhone((string) $row['phone'], $canReveal);
        }
        unset($row);

        return ['rows' => $rows, 'total' => $total, 'limit' => $limit];
    }

    /** @return array<int, string> */
    public function shopChoices(): array
    {
        $choices = [];
        foreach ($this->team->rows('SELECT id, name FROM team_shop ORDER BY id') as $row) {
            $choices[(int) $row['id']] = (string) $row['name'];
        }

        return $choices;
    }

    private function formatDocument(string $value, bool $reveal): string
    {
        $value = trim($value);
        if ($value === '') {
            return '—';
        }
        if ($reveal) {
            return $value;
        }
        $len = strlen($value);
        if ($len <= 4) {
            return str_repeat('•', $len);
        }

        return str_repeat('•', max(0, $len - 4)) . substr($value, -4);
    }

    private function formatEmail(string $email, bool $reveal): string
    {
        $email = trim($email);
        if ($email === '') {
            return '—';
        }
        if ($reveal || !str_contains($email, '@')) {
            return $email;
        }
        [$local, $domain] = explode('@', $email, 2);

        return mb_substr($local, 0, 1) . '***@' . $domain;
    }

    private function formatPhone(string $phone, bool $reveal): string
    {
        $phone = trim($phone);
        if ($phone === '') {
            return '—';
        }
        if ($reveal || strlen($phone) <= 4) {
            return $phone;
        }

        return str_repeat('•', strlen($phone) - 4) . substr($phone, -4);
    }

    public static function importTemplateCsv(): string
    {
        $file = fopen('php://temp', 'r+');
        if ($file === false) {
            throw new DomainException('无法生成导入模板');
        }
        fwrite($file, "\xEF\xBB\xBF");
        fputcsv($file, self::CSV_HEADERS);
        fputcsv($file, ['player_001', '张三', 'zhang@example.com', '+5511999990000', 'cpf', '12345678901', 'Rua Example 1']);
        rewind($file);
        $csv = stream_get_contents($file) ?: '';
        fclose($file);

        return $csv;
    }

    /**
     * @return list<array<string, string>>
     */
    public function parseImportCsv(string $raw): array
    {
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
        $lines = preg_split('/\r\n|\n|\r/', trim($raw)) ?: [];
        if ($lines === []) {
            throw new DomainException('CSV 文件为空');
        }
        $header = str_getcsv(array_shift($lines));
        $header = array_map(static fn ($cell) => strtolower(trim((string) $cell)), $header);
        $indexes = [];
        foreach (self::CSV_HEADERS as $col) {
            $pos = array_search($col, $header, true);
            if ($col === 'merchant_user_id' && $pos === false) {
                throw new DomainException('缺少表头 merchant_user_id');
            }
            $indexes[$col] = $pos;
        }
        $rows = [];
        foreach ($lines as $lineNo => $line) {
            if (trim($line) === '') {
                continue;
            }
            $cells = str_getcsv($line);
            $row = [];
            foreach (self::CSV_HEADERS as $col) {
                $idx = $indexes[$col];
                $row[$col] = $idx === false ? '' : trim((string) ($cells[$idx] ?? ''));
            }
            if ($row['merchant_user_id'] === '') {
                throw new DomainException('第 ' . ($lineNo + 2) . ' 行缺少 merchant_user_id');
            }
            $rows[] = $row;
        }
        if ($rows === []) {
            throw new DomainException('没有可导入的数据行');
        }
        if (count($rows) > self::IMPORT_MAX_ROWS) {
            throw new DomainException('单次最多导入 ' . self::IMPORT_MAX_ROWS . ' 条');
        }

        return $rows;
    }

    /** @return array{created: int, updated: int} */
    public function batchUpsert(int $shopId, array $rows): array
    {
        $created = 0;
        $updated = 0;
        $this->team->tx(function () use ($shopId, $rows, &$created, &$updated): void {
            foreach ($rows as $row) {
                $uid = $row['merchant_user_id'];
                Team::check($uid !== '' && mb_strlen($uid) <= 80, 'merchant_user_id 无效：' . $uid);
                $name = mb_substr($row['name'] ?? '', 0, 120);
                $email = mb_substr($row['email'] ?? '', 0, 160);
                $phone = mb_substr($row['phone'] ?? '', 0, 32);
                $docType = mb_substr($row['document_type'] ?? '', 0, 24);
                $docNumber = mb_substr($row['document_number'] ?? '', 0, 80);
                $address = mb_substr($row['address'] ?? '', 0, 255);
                $existing = $this->team->one(
                    'SELECT id FROM fizzpay_merchant_user WHERE shop_id=? AND merchant_user_id=?',
                    [$shopId, $uid]
                );
                if ($existing) {
                    $this->team->rows(
                        'UPDATE fizzpay_merchant_user SET name=?, email=?, phone=?, document_type=?, document_number=?, address=?, updated_at=UTC_TIMESTAMP() WHERE id=?',
                        [$name, $email, $phone, $docType, $docNumber, $address, (int) $existing['id']]
                    );
                    ++$updated;
                } else {
                    $this->team->rows(
                        'INSERT INTO fizzpay_merchant_user(shop_id, merchant_user_id, name, email, phone, document_type, document_number, address, created_at, updated_at) VALUES(?,?,?,?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())',
                        [$shopId, $uid, $name, $email, $phone, $docType, $docNumber, $address]
                    );
                    ++$created;
                }
            }
        });

        return ['created' => $created, 'updated' => $updated];
    }
}