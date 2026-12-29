<?php

namespace Catch\Plugin\Tests;

use Catch\Middleware\AuthMiddleware;
use Catch\Plugin\Commands\InstallCommand;
use Catch\Plugin\Exceptions\InstallFailedException;
use Catch\Plugin\Exceptions\UnInstallFailedException;
use Catch\Plugin\Services\PluginInstallService;
use Illuminate\Config\Repository;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class ProductionEnvironmentTest extends TestCase
{
    private Application $app;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = new Application(dirname(__DIR__));
        $this->app->instance('env', 'local');
        $this->app->instance('files', new Filesystem());
        $this->app->instance('config', new Repository([
            'catch.route.prefix' => 'api',
            'plugin.plugin_host' => 'https://market.invalid',
        ]));
        Facade::setFacadeApplication($this->app);
        // 模拟后台已登录，验证有权限的用户也受生产环境限制。
        $this->app->instance(AuthMiddleware::class, new class {
            public function handle($request, $next)
            {
                return $next($request);
            }
        });
        require dirname(__DIR__).'/routes/api.php';
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Application::setInstance(null);
        parent::tearDown();
    }

    public function test_production_blocks_management_even_with_routes_cached_locally(): void
    {
        $router = $this->app['router'];
        $router->setCompiledRoutes($router->getRoutes()->compile());
        $this->app->instance('env', 'production');

        $paths = [
            'auth/login', 'auth/logout', 'auth/user', 'categories', '', 'installed',
            'check-installed', 'install-stream', 'uninstall-stream',
        ];
        foreach ($paths as $path) {
            $method = in_array($path, ['auth/login', 'auth/logout', 'install-stream', 'uninstall-stream'], true) ? 'POST' : 'GET';
            $request = Request::create('/api/plugins/'.$path, $method);
            $this->app->instance('request', $request);
            $response = $router->dispatch($request);
            self::assertSame(403, $response->getStatusCode(), $path);
        }
    }

    public function test_local_management_remains_available(): void
    {
        $request = Request::create('/api/plugins/check-installed');
        $this->app->instance('request', $request);
        $response = $this->app['router']->dispatch($request);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['installed' => false], $response->getData(true));
    }

    public function test_production_skips_manager_setup(): void
    {
        $this->app->instance('env', 'production');
        $command = new InstallCommand();
        $command->setLaravel($this->app);
        $tester = new CommandTester($command);
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('生产环境已禁用插件管理', $tester->getDisplay());
    }

    public function test_only_the_manager_view_is_replaced_in_production(): void
    {
        $router = $this->app['router'];
        $entry = '/api/plugins/plugin/index';
        $request = Request::create($entry);
        $this->app->instance('request', $request);
        $local = $router->dispatch($request)->getData(true);
        self::assertSame('/index.vue', $local['entry']);
        self::assertArrayHasKey('/usePluginStream.ts', $local['files']);

        $this->app->instance('env', 'production');
        $request = Request::create($entry);
        $this->app->instance('request', $request);
        $production = $router->dispatch($request)->getData(true);
        self::assertSame(['/Disabled.vue'], array_keys($production['files']));
        $view = $router->getRoutes()->match(Request::create('/api/plugins/example/demo/index'));
        self::assertSame([AuthMiddleware::class], $router->gatherRouteMiddleware($view));
    }

    public function test_direct_install_stops_before_any_work(): void
    {
        $this->app->instance('env', 'production');
        $unexpected = fn () => self::fail('Unexpected installation activity');
        $this->expectException(InstallFailedException::class);
        $this->expectExceptionMessage('生产环境已禁用插件安装和更新');
        (new PluginInstallService())->install('example/demo', '1.0', '1', $unexpected, $unexpected);
    }

    public function test_direct_uninstall_stops_before_any_work(): void
    {
        $this->app->instance('env', 'production');
        $unexpected = fn () => self::fail('Unexpected uninstallation activity');
        $this->expectException(UnInstallFailedException::class);
        $this->expectExceptionMessage('生产环境已禁用插件卸载');
        (new PluginInstallService())->uninstall('example/demo', $unexpected, $unexpected);
    }
}
