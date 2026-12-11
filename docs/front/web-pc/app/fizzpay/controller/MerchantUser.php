<?php

declare(strict_types=1);

namespace app\fizzpay\controller;

use app\fizzpay\service\Database;
use app\fizzpay\service\MerchantUserDirectory;
use app\fizzpay\service\Team;
use DomainException;

class MerchantUser extends MerchantPage
{
    /**
     * 商户侧用户档案
     * @menu true
     */
    public function index()
    {
        $team = new Team(Database::connect());
        $access = $this->merchantScope($team);
        $context = $access['context'];
        $canView = $access['platform']
            || in_array('merchant_users', $context['rights'], true)
            || in_array('payin', $context['rights'], true);
        $shop = (int) $context['shop_id'];
        $title = '用户管理';
        $scope = $access['platform'] ? ['shop' => $shop] : ['merchant' => '1'];
        $url = static fn (array $data = []): string => '/fizzpay/merchant_user/index.html?' . http_build_query($data + ['panel' => '1'] + $scope);
        $templateUrl = '/fizzpay/merchant_user/import_template.html?' . http_build_query(['panel' => '1'] + $scope);
        if ($this->request->get('panel') !== '1') {
            return $this->frame($title, $url());
        }
        $query = trim((string) $this->request->get('q', ''));
        $number = max(1, min(10000, (int) $this->request->get('number', 1)));
        $canImport = $canView;
        $canReveal = !$access['platform'] && in_array('payer', $context['rights'], true);
        $directory = new MerchantUserDirectory($team);
        $csrf = (string) ($access['csrf'] ?? '');
        $error = '';
        $notice = $this->request->get('imported') === '1'
            ? '批量导入完成：新增 ' . (int) $this->request->get('created', 0) . ' 条，更新 ' . (int) $this->request->get('updated', 0) . ' 条。'
            : '';
        $importDraft = false;
        if ($this->request->isPost() && $this->request->post('op') === 'import_csv') {
            try {
                Team::check($canImport, '当前角色无权导入用户档案');
                if (!$access['platform']) {
                    Team::check(is_string($this->request->post('csrf')) && hash_equals($csrf, (string) $this->request->post('csrf')), '页面已过期，请刷新后重试');
                }
                $upload = $this->request->file('import_file');
                Team::check($upload && $upload->isValid(), '请选择有效的 CSV 文件');
                $content = (string) file_get_contents($upload->getPathname());
                $rows = $directory->parseImportCsv($content);
                $stats = $directory->batchUpsert($shop, $rows);
                $this->redirect($url(['imported' => '1', 'created' => $stats['created'], 'updated' => $stats['updated']]), 303);
            } catch (DomainException $exception) {
                $error = $exception->getMessage();
                $importDraft = true;
            }
        }
        $result = $canView
            ? $directory->listing($shop, $query, $number, $canReveal)
            : ['rows' => [], 'total' => 0, 'limit' => 50];
        $viewDenied = !$canView ? '当前角色无权查看用户档案，请联系 Owner 在「团队 → 商户角色」中授予「查看商户侧用户 KYC 档案」或「查看收款」。' : '';
        $shopChoices = $access['choices'];
        $escape = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        ob_start();
        require dirname(__DIR__) . '/view/layout/start.php';
        require dirname(__DIR__) . '/view/merchantuser/index.php';
        require dirname(__DIR__) . '/view/layout/end.php';

        return response(ob_get_clean())->header(['Cache-Control' => 'no-store', 'X-Frame-Options' => 'SAMEORIGIN']);
    }

    /**
     * 批量导入 CSV 模板下载
     */
    public function importTemplate()
    {
        $team = new Team(Database::connect());
        $access = $this->merchantScope($team);
        $context = $access['context'];
        $canView = $access['platform']
            || in_array('merchant_users', $context['rights'], true)
            || in_array('payin', $context['rights'], true);
        Team::check($canView, '当前角色无权下载导入模板');
        $csv = MerchantUserDirectory::importTemplateCsv();

        return response($csv)->header([
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="merchant-users-template.csv"',
            'Cache-Control' => 'no-store',
        ]);
    }
}