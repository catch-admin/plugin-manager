<?php

namespace Catch\Plugin\Http\Controllers;

use Catch\Base\CatchController as Controller;
use Catch\Exceptions\FailedException;
use Catch\Plugin\Services\PluginApiService;
use Catch\Plugin\Services\PluginInstallService;
use Catch\Plugin\Support\CollectVueDepsFile;
use Catch\Plugin\Support\InstalledPluginManager;
use Catch\Plugin\Support\Plugin;
use Catch\Plugin\Support\PluginPackage;
use Catch\Support\SseResponse;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

class PluginController extends Controller
{
    public function __construct(
        protected PluginApiService $pluginApi,
        protected PluginInstallService $installService
    ) {
        // 按请求检查运行环境，避免路由缓存固化构建时的环境。
        $this->middleware(function (Request $request, Closure $next) {
            if (app()->isProduction()) {
                return new JsonResponse(['message' => '生产环境已禁用插件管理'], 403);
            }

            return $next($request);
        })->except(['entry', 'pluginView']);

        $this->middleware(function (Request $request, Closure $next) {
            if (!$this->getLoginUser()->isSuperAdmin()) {
                return new JsonResponse(['message' => '仅超级管理员可管理插件'], 403);
            }

            if (!$request->isMethod('POST') || !$request->isJson()) {
                return new JsonResponse(['message' => '请使用 JSON POST 请求'], 400);
            }

            return $next($request);
        })->only(['installStream', 'uninstallStream']);
    }

    /**
     * 登录获取 Token
     */
    public function login(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        $result = $this->pluginApi->login(
            $request->get('email'),
            $request->get('password')
        );

        if (! $result['success']) {
            throw new FailedException('登录失败');
        }

        $result['data']['token'] = base64_encode($result['data']['token']);

        return $result['data'];
    }

    /**
     * 登出
     */
    public function logout(Request $request)
    {
        $token = $request->get('token');

        if (!$token) {
            throw new FailedException('Token 不能为空');
        }

        $result = $this->pluginApi->logout($token);

        if (!$result) {
            throw new FailedException('登出失败');
        }

        return $result;
    }

    /**
     * 获取当前用户信息
     */
    public function user(Request $request)
    {
        $token = $request->get('token');

        if (!$token) {
            throw new FailedException('Token 不能为空');
        }

        $result = $this->pluginApi->getUser($token);

        if (!$result) {
            throw new FailedException('获取用户信息失败');
        }

        return $result;
    }

    /**
     * 获取分类列表（token 可选）
     */
    public function categories(Request $request)
    {
        $token = $request->get('token', '');

        $result = $this->pluginApi->getCategories($token);

        if (!$result) {
            throw new FailedException('获取分类列表失败');
        }

        return $result;
    }

    /**
     * 获取插件列表（token 可选）
     */
    public function index(Request $request)
    {
        $token = $request->get('token', '');

         $filters = $request->only([
            'title',
            'category_id',
            'is_free',
            'is_official',
            'per_page',
            'page'
        ]);

        $result = $this->pluginApi->getPlugins($token, $filters);

        if ($result['success']) {
            $data = collect($result['data']['data'])->map(function ($plugin) {
                $pluginManager = new InstalledPluginManager();
                // 通过 plugin_id 检查是否已安装
                $plugin['is_installed'] = $pluginManager->isInstalledById((string) $plugin['id']);

                // 如果已安装，添加本地安装信息
                if ($plugin['is_installed']) {
                    $localInfo = $pluginManager->getById((string) $plugin['id']);
                    $plugin['installed_version'] = $localInfo['version'] ?? null;
                    $plugin['installed_at'] = $localInfo['installed_at'] ?? null;
                    $plugin['composer_name'] = $localInfo['name'] ?? null; // Composer 包名
                }
                $plugin['detail_url'] = config('plugin.plugin_host') . '/plugins/s/' . $plugin['id'];

                return $plugin;
            })->toArray();

            return new LengthAwarePaginator($data, $result['data']['total'], $result['data']['per_page'], $result['data']['current_page']);
        }

        throw new FailedException('获取插件列表失败');
    }

    /**
     * 获取已安装插件列表
     */
    public function installed()
    {
        $pluginManager = new InstalledPluginManager();
        return $pluginManager->getAll();
    }

    /**
     * 检查插件是否已安装
     */
    public function checkInstalled(Request $request)
    {
        $pluginId = $request->get('plugin_id');
        $name = $request->get('name');

        $pluginManager = new InstalledPluginManager();

        if ($pluginId) {
            return ['installed' => $pluginManager->isInstalledById($pluginId)];
        }

        if ($name) {
            return ['installed' => $pluginManager->isInstalled($name)];
        }

        return ['installed' => false];
    }

    /**
     * SSE 流式安装插件
     */
    public function installStream(Request $request)
    {
        $token = $request->json('token');
        $id = $request->json('id');
        $version = $request->json('version');
        if (!is_string($token) || !PluginPackage::validId($id) || !PluginPackage::validVersion($version)
            || !$this->pluginApi->validToken($token)) {
            return new JsonResponse(['message' => '插件安装参数无效'], 422);
        }

        $release = $this->pluginApi->release($id, $version);
        if (!$release) {
            return new JsonResponse(['message' => '插件版本不可用，请刷新插件市场'], 422);
        }

        return SseResponse::create(function (SseResponse $sse) use ($token, $id, $version, $release) {
            if (!$this->pluginApi->checkPermission($token, $id, $version)) {
                $sse->error('😭暂无安装权限, 请到官网购买该插件之后再来安装');
                return;
            }

            $sse->log('开始安装插件...');

            $result = $this->installService->install(
                $release['name'],
                $version,    // 版本
                $id,         // 插件 ID（用于记录）
                fn($step, $percent, $message) => $sse->progress($step, $percent, $message),
                fn($message, $type) => $sse->log($message, $type),
                $release['type'],
                $token      // 认证 Token（下载时需要）
            );

            $sse->complete($result);
        });
    }

    /**
     * SSE 流式卸载插件
     */
    public function uninstallStream(Request $request)
    {
        $name = $request->json('name');
        if (!PluginPackage::validName($name, false)) {
            return new JsonResponse(['message' => '插件包名无效'], 422);
        }

        return SseResponse::create(function (SseResponse $sse) use ($name) {
            $sse->log('开始卸载插件...');

            $result = $this->installService->uninstall(
                $name,
                fn($step, $percent, $message) => $sse->progress($step, $percent, $message),
                fn($message, $type) => $sse->log($message, $type)
            );

            $sse->complete($result);
        });
    }

    /**
     * 加载 Plugin 扩展包自身的 vue 视图
     *
     * @param $path
     * @return array
     */
    public function entry($path)
    {
        // 兼容已存在的后台菜单，生产环境只返回提示页。
        if (app()->isProduction()) {
            $path = 'Disabled.vue';
        }

        if (! str_ends_with($path, '.vue')) {
            $path .= '.vue';
        }

        $basePath = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'resource' . DIRECTORY_SEPARATOR . 'view';
        $filePath = $basePath . DIRECTORY_SEPARATOR . $path;

        if (! file_exists($filePath)) {
            throw new FailedException('页面未找到');
        }

        return [
            'entry' => '/' . $path,
            'files' => CollectVueDepsFile::collectFilesWithDeps($filePath, $basePath)
        ];
    }

    /**
     * 通用插件视图路由
     *
     * 路径格式: /{plugin_name}/{path}
     * 例如: /test/test/user/index → 插件 test/test 的 resource/view/user/index.vue
     *
     * @param string $pluginName vendor/package 格式的插件名
     * @param string $path 文件路径
     * @return array
     */
    public function pluginView(string $pluginName, string $path): array
    {
        try {
            // 组合插件名（plugin_name 是 vendor，path 的第一段是 package）
            $segments = explode('/', $path);
            $plugin = $pluginName . '/' . array_shift($segments);
            $filename = implode('/', $segments);

            if (empty($filename)) {
                throw new FailedException('缺少文件路径');
            }

            return Plugin::render($plugin, $filename);
        } catch (\Throwable $e) {
            throw new FailedException($e->getMessage());
        }
    }
}
