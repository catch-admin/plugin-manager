# CatchAdmin 插件管理

> [!WARNING]
> **请勿在生产环境使用插件管理功能。**
> 安装、更新或卸载插件可能执行第三方代码，修改项目文件和数据库。请先备份代码和数据，在本地完成变更和测试后再随项目部署。

CatchAdmin 的插件管理系统，提供插件的安装、卸载、启用、禁用等功能。

## 安装

```bash
composer require --dev catchadmin/plugin
```

## 生产环境

Laravel 运行环境为 `APP_ENV=production` 时，插件市场和在线管理接口返回 HTTP 403，安装服务拒绝安装、更新和卸载。已安装插件的业务路由和视图仍正常加载。

生产环境执行 `catch:plugin-install` 会跳过插件管理菜单和视图安装。已有菜单仅显示禁用提示。使用配置缓存的项目，修改 `APP_ENV` 后需重新执行 `php artisan config:cache`。

## 在线安装和升级

仅后台超级管理员可在非生产环境安装、更新或卸载。安装和卸载接口改用带后台令牌的 JSON POST，响应仍为 SSE 进度流。升级后请重新生成路由缓存（如已启用），并刷新插件管理页面。旧版 GET 调用已停用。

安装前先加载插件市场列表，服务端从中读取包名、类型和可选版本。列表缓存 30 分钟，过期后需刷新。多实例部署请共享缓存，避免使用仅在单次请求内有效的缓存驱动。插件市场需使用受信任的 HTTPS 证书并直接返回授权结果和下载内容，不接受重定向。

## 功能

- 插件在线市场
- 本地插件管理
- 插件安装/卸载/启用/禁用
- 插件生命周期钩子（Hook）
- 插件初始化命令

## 命令

### 初始化插件

```bash
php artisan catch:plugin-init
```

交互式创建新插件，包括：
- 插件标题和包名
- 插件类型（library / plugin/ module/ project）
- ServiceProvider（可选）
- Hook 文件（可选）

### 其他命令

```bash
# 安装插件
php artisan catch:plugin-install

# 打包插件
php artisan catch:plugin-pack
```

## Hook 系统

插件可以定义生命周期钩子：

```php
// src/Hook.php
class Hook
{
    public static function afterInstall(array $pluginInfo): void
    {
        // 安装后执行
        Artisan::call('migrate', [
            '--path' => 'vendor/my/plugin/database/migrations',
        ]);
    }

    public static function beforeUninstall(array $pluginInfo): void
    {
        // 卸载前执行
    }
}
```

详细文档请参考 [catchadmin/plugin-hook](https://github.com/catch-admin/plugin-hook)。

## 许可证

MIT
