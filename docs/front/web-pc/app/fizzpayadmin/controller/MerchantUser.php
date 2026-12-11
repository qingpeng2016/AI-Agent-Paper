<?php

declare(strict_types=1);

namespace app\fizzpayadmin\controller;

use app\fizzpay\service\Database;
use app\fizzpay\service\MerchantUserDirectory;
use app\fizzpay\service\Team;

class MerchantUser extends Page
{
    public const NODE = 'fizzpayadmin/merchant_user/index';

    /**
     * 商户侧用户 KYC 档案（OpenAPI 批量导入）
     * @auth true
     * @menu true
     */
    public function index()
    {
        $this->requireNode(self::NODE);
        $title = '用户管理';
        if ($this->request->get('panel') !== '1') {
            return $this->panel($title, self::NODE);
        }
        $team = new Team(Database::connect());
        $directory = new MerchantUserDirectory($team);
        $shopId = max(0, (int) $this->request->get('shop', 0));
        $query = trim((string) $this->request->get('q', ''));
        $number = max(1, min(10000, (int) $this->request->get('number', 1)));
        $shopChoices = $directory->shopChoices();
        if ($shopId > 0 && !isset($shopChoices[$shopId])) {
            abort(404, '未找到该商户');
        }
        $result = $directory->listingOperations($shopId, $query, $number, false);
        $url = static fn (array $params = []): string => sysuri(self::NODE, $params + ['panel' => '1']);

        return $this->render('merchant_user/index', compact(
            'title',
            'shopId',
            'shopChoices',
            'query',
            'number',
            'result',
            'url',
        ));
    }
}