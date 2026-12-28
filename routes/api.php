<?php

use Illuminate\Support\Facades\Route;
use Catch\Plugin\Http\Controllers\PluginController;
use Catch\Middleware\AuthMiddleware;

// 插件 API 路由
Route::prefix(config('catch.route.prefix') . '/plugins')->middleware(AuthMiddleware::class)->group(function () {
    // Plugin 扩展包自身的视图
    Route::get('/plugin/{path}', [PluginController::class, 'entry'])->where('path', '.*');

    // 无需认证的路由（使用插件市场自己的 token）
    Route::withoutMiddleware(AuthMiddleware::class)->group(function () {
        // 登录接口
        Route::post('auth/login', [PluginController::class, 'login']);

        // 分类和插件列表（可选认证）
        Route::get('categories', [PluginController::class, 'categories']);
        Route::get('/', [PluginController::class, 'index']);

        // 已安装插件相关
        Route::get('installed', [PluginController::class, 'installed']);
        Route::get('check-installed', [PluginController::class, 'checkInstalled']);
    });

    // 由后台超级管理员发起，进度通过 POST 响应流返回。
    Route::post('install-stream', [PluginController::class, 'installStream']);
    Route::post('uninstall-stream', [PluginController::class, 'uninstallStream']);

    // 其他认证路由（需要后台认证）
    Route::prefix('auth')->group(function () {
        Route::post('logout', [PluginController::class, 'logout']);
        Route::get('user', [PluginController::class, 'user']);
    });

    // 通用插件视图路由（放在最后，作为兜底路由）
    // 格式：/{vendor}/{package}/{...filepath}
    // 例如：/test/test/index → 插件 test/test 的 resource/view/index.vue
    Route::get('/{plugin_name}/{path}', [PluginController::class, 'pluginView'])->where('path', '.*');
});


