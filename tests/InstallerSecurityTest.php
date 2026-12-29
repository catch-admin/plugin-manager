<?php

namespace Catch\Plugin\Tests;

use Catch\Middleware\AuthMiddleware;
use Catch\Plugin\Exceptions\ComposerException;
use Catch\Plugin\Exceptions\NpmPackageException;
use Catch\Plugin\Services\PluginApiService;
use Catch\Plugin\Support\ComposerPackageInstaller;
use Catch\Plugin\Support\NpmPackageInstaller;
use Catch\Plugin\Support\PluginPackage;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Config\Repository;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;

class InstallerSecurityTest extends TestCase
{
    private Application $app;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = new Application(dirname(__DIR__));
        $this->app->instance('env', 'local');
        $this->app->instance('files', new Filesystem());
        $this->app->instance('cache', new CacheRepository(new ArrayStore()));
        $this->app->instance('config', new Repository([
            'catch' => ['route' => ['prefix' => 'api']],
            'plugin' => ['plugin_host' => 'https://market.invalid'],
        ]));
        Facade::setFacadeApplication($this->app);
        Http::preventStrayRequests();
        Process::fake()->preventStrayProcesses();
        require dirname(__DIR__).'/routes/api.php';
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Application::setInstance(null);
        parent::tearDown();
    }

    public function test_compiled_routes_require_post_and_backend_authentication(): void
    {
        $this->app->instance(AuthMiddleware::class, new class {
            public function handle($request, $next)
            {
                return new JsonResponse([], 401);
            }
        });
        $router = $this->app['router'];
        $router->setCompiledRoutes($router->getRoutes()->compile());
        foreach (['install-stream', 'uninstall-stream'] as $action) {
            $url = '/api/plugins/'.$action;
            $request = Request::create($url, 'POST');
            $this->app->instance('request', $request);
            self::assertSame(401, $router->dispatch($request)->getStatusCode());
            try {
                $router->getRoutes()->match(Request::create($url));
                self::fail('GET matched a management route');
            } catch (MethodNotAllowedHttpException $e) {
                self::assertStringContainsString('POST', $e->getHeaders()['Allow']);
            }
        }
    }

    public function test_only_super_admin_can_reach_input_checks(): void
    {
        $guard = new class extends User {
            public bool $admin = false;

            public function guard($name)
            {
                return $this;
            }

            public function user()
            {
                return $this;
            }

            public function isSuperAdmin(): bool
            {
                return $this->admin;
            }
        };
        Auth::swap($guard);
        $router = $this->app['router'];
        foreach ([false, true] as $admin) {
            $guard->admin = $admin;
            foreach (['install-stream', 'uninstall-stream'] as $action) {
                $request = Request::create('/api/plugins/'.$action, 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}');
                $this->app->instance('request', $request);
                $response = $router->dispatch($request);
                self::assertSame($admin ? 422 : 403, $response->getStatusCode());
            }
        }
        Http::assertNothingSent();
        Process::assertNothingRan();
    }

    public function test_only_known_market_releases_can_be_selected(): void
    {
        Http::fake([
            'https://market.invalid/api/plugins' => Http::response([
                'success' => true,
                'data' => ['data' => [[
                    'id' => '123', 'mark' => 'example/extension', 'type' => 'library',
                    'versions' => [['name' => '1.2.3']],
                ]]],
            ]),
            'https://market.invalid/api/plugins/123/verify/1.2.3' => Http::response(['success' => true]),
        ]);
        $api = new PluginApiService();
        $token = base64_encode('test-market-token');
        self::assertNull($api->release('123', '1.2.3'));
        $api->getPlugins($token);
        self::assertSame('example/extension', $api->release('123', '1.2.3')['name']);
        self::assertNull($api->release('123', '1.2.4'));
        self::assertNull($api->release('456', '1.2.3'));
        self::assertTrue($api->checkPermission($token, '123', '1.2.3'));
        Http::assertSentCount(2);
    }

    public function test_authorization_rejects_invalid_segments_and_fails_closed(): void
    {
        $api = new PluginApiService();
        $token = base64_encode('test-market-token');
        self::assertFalse($api->checkPermission($token, 'invalid/id', '1.0.0'));
        self::assertFalse($api->checkPermission($token, '123', 'latest'));
        self::assertFalse($api->checkPermission($token, '123', '1.0.0/other'));
        self::assertFalse($api->checkPermission('', '123', '1.0.0'));
        self::assertFalse(PluginPackage::validRelease('example/demo', '1.0.0', '123', 'unknown'));
        self::assertFalse(PluginPackage::validRelease('example', '1.0.0', '123', 'library'));
        self::assertTrue(PluginPackage::validRelease('example/demo', 'v1.0.0-rc.1', '123', 'library'));
        Http::assertNothingSent();
        Http::fake(fn () => Http::response(['success' => 'false']));
        self::assertFalse($api->checkPermission($token, '123', '1.0.0'));
    }

    public function test_market_requires_https_and_rejects_redirects(): void
    {
        $token = base64_encode('test-market-token');
        config(['plugin.plugin_host' => 'http://market.invalid']);
        self::assertFalse((new PluginApiService())->checkPermission($token, '1', '1.0.0'));
        Http::assertNothingSent();

        config(['plugin.plugin_host' => 'https://market.invalid']);
        Http::fake([
            'https://market.invalid/api/plugins/1/verify/1.0.0' => Http::response([], 302, [
                'Location' => 'https://other.invalid/',
            ]),
            'https://other.invalid/*' => Http::response(['success' => true]),
        ]);
        self::assertFalse((new PluginApiService())->checkPermission($token, '1', '1.0.0'));
        Http::assertSentCount(1);
    }

    public function test_composer_and_yarn_receive_separate_arguments(): void
    {
        $composer = new ComposerPackageInstaller();
        $composer->token('test-market-token')->install('example/demo', '1.2.3');
        $composer->uninstall('example/demo');
        $yarn = new NpmPackageInstaller();
        $yarn->installMultiple(['@example/ui' => '^2.0', 'demo' => '~1.0'], true);
        $yarn->uninstall('@example/ui');
        Process::assertRanInOrder([
            ['composer', 'require', '--ignore-platform-reqs', '--no-interaction', '--no-ansi', '--no-cache', '--', 'example/demo:1.2.3'],
            ['composer', 'remove', '--ignore-platform-reqs', '--no-interaction', '--no-ansi', '--', 'example/demo'],
            ['yarn', 'add', '--dev', '@example/ui@^2.0', 'demo@~1.0'],
            ['yarn', 'remove', '@example/ui'],
        ]);
    }

    public function test_invalid_package_input_never_starts_a_process(): void
    {
        $composer = new ComposerPackageInstaller();
        $yarn = new NpmPackageInstaller();
        foreach ([
            fn () => $composer->install('invalid name', '1.0'),
            fn () => $composer->install('example/demo', "1.0\n"),
            fn () => $composer->uninstall('-invalid'),
            fn () => $yarn->install('-invalid', '1.0'),
            fn () => $yarn->uninstall('invalid name'),
        ] as $operation) {
            try {
                $operation();
                self::fail('Invalid input accepted');
            } catch (ComposerException|NpmPackageException) {
                Process::assertNothingRan();
            }
        }
    }
}
