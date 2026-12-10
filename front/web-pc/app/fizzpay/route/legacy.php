<?php

declare(strict_types=1);

use think\facade\Route;

// Existing administrator bookmarks may still point at the retired default page.
Route::get('provider/index', static function () {
    $home = sysuri('admin/index/index');
    if (request()->isAjax()) {
        return json(['code' => 1, 'info' => '上游管理入口已移除，正在返回后台首页。', 'url' => $home]);
    }
    return redirect($home);
})->completeMatch();
