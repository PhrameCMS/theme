<?php

declare(strict_types=1);

namespace PhrameCms\Theme\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use PhrameCms\Config\Contract\ConfigSchemaProviderInterface;
use PhrameCms\Config\Contract\ConfigStorageInterface;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\TaggedContainerInterface;
use PhrameCms\Core\Exception\ContainerException;
use PhrameCms\Core\Kernel;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\RouteCollection;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\Theme\Asset\AssetRegistry;
use PhrameCms\Theme\Config\SiteSettingsResolver;
use PhrameCms\Theme\Config\SiteSettingsSchemaProvider;
use PhrameCms\Theme\Contract\HtmlResponderInterface;
use PhrameCms\Theme\Contract\SiteAssetProviderInterface;
use PhrameCms\Theme\Contract\SiteTemplateNamespaceProviderInterface;
use PhrameCms\Theme\Contract\SiteThemeInterface;
use PhrameCms\Theme\Contract\TemplateFilterDefinition;
use PhrameCms\Theme\Contract\TemplateFilterProviderInterface;
use PhrameCms\Theme\Contract\TemplateRendererInterface;
use PhrameCms\Theme\Contract\ThemeAwareTemplateRendererInterface;
use PhrameCms\Theme\Exception\ThemeException;
use PhrameCms\Theme\Http\StaticAssetResponder;
use PhrameCms\Theme\Routing\ThemeRouteProvider;
use PhrameCms\Theme\ThemeModule;
use PhrameCms\Theme\ThemeRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use stdClass;

final class ThemeModuleTest extends TestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            self::removeDirectory($dir);
        }
        $this->tempDirs = [];
    }

    public function testHeadlessBootRegistersZeroThemeAssetRoutesAndIsolatesNamedServices(): void
    {
        $module = new ThemeModule();
        self::assertSame(ThemeModule::NAME, $module->name());
        self::assertSame([RoutingModule::NAME], $module->dependencies());

        $kernel = new Kernel([
            new RoutingModule(),
            $module,
        ]);
        $kernel->boot();

        $container = $kernel->container();

        // Named services exist; bare ThemeRegistry::class and AssetRegistry::class do NOT collide
        self::assertFalse($container->has(ThemeRegistry::class));
        self::assertFalse($container->has(AssetRegistry::class));
        self::assertTrue($container->has(ThemeModule::SITE_THEME_REGISTRY_SERVICE));
        self::assertTrue($container->has(ThemeModule::SITE_ASSET_REGISTRY_SERVICE));
        self::assertTrue($container->has(ThemeModule::SITE_RENDERER_SERVICE));
        self::assertInstanceOf(TemplateRendererInterface::class, $container->get(TemplateRendererInterface::class));
        self::assertInstanceOf(ThemeAwareTemplateRendererInterface::class, $container->get(ThemeAwareTemplateRendererInterface::class));
        self::assertInstanceOf(HtmlResponderInterface::class, $container->get(HtmlResponderInterface::class));
        self::assertInstanceOf(StaticAssetResponder::class, $container->get(StaticAssetResponder::class));

        /** @var ThemeRegistry<SiteThemeInterface> $registry */
        $registry = $container->get(ThemeModule::SITE_THEME_REGISTRY_SERVICE);
        self::assertTrue($registry->isEmpty());

        // SiteSettingsSchemaProvider is auto-tagged when phramecms/config is present
        self::assertInstanceOf(TaggedContainerInterface::class, $container);
        $schemaProviders = iterator_to_array($container->tagged(ConfigSchemaProviderInterface::SERVICE_TAG), false);
        self::assertCount(1, $schemaProviders);
        self::assertInstanceOf(SiteSettingsSchemaProvider::class, $schemaProviders[0]);

        // Headless site exposes ZERO /theme/assets/* routes
        $routes = $container->get(RouteCollection::class);
        self::assertInstanceOf(RouteCollection::class, $routes);
        self::assertSame([], $routes->all());

        $httpKernel = $container->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);
        $psr17 = new Psr17Factory();

        $assetResp = $httpKernel->handle($psr17->createServerRequest('GET', '/theme/assets/site.css'));
        self::assertSame(404, $assetResp->getStatusCode());

        $extResp = $httpKernel->handle($psr17->createServerRequest('GET', '/theme/assets/ext/widgets/widget.js'));
        self::assertSame(404, $extResp->getStatusCode());
    }

    public function testFullSiteThemeAssetOverridesFiltersAndLiveThemeSwitch(): void
    {
        $themeATemplates = $this->createTempDir();
        $themeAAssets = $this->createTempDir();
        $themeBTemplates = $this->createTempDir();
        $themeBAssets = $this->createTempDir();
        $siteOverrides = $this->createTempDir();
        $assetOverrides = $this->createTempDir();
        $moduleTemplates = $this->createTempDir();
        $extAssets = $this->createTempDir();

        file_put_contents($themeATemplates . '/home.html.twig', 'A:{{ theme.site_name }}:{{ "hi"|site_shout }}:{{ theme.stylesheets|join(",") }}');
        file_put_contents($themeAAssets . '/site.css', '/* theme A */');
        file_put_contents($themeAAssets . '/banner.svg', '<svg id="a"/>');
        file_put_contents($themeBTemplates . '/home.html.twig', 'B:{{ theme.site_name }}:{{ theme.variables.mood }}');
        file_put_contents($themeBAssets . '/site.css', '/* theme B */');
        file_put_contents($assetOverrides . '/site.css', '/* project override */');
        file_put_contents($moduleTemplates . '/box.html.twig', 'BOX:{{ title }}');
        file_put_contents($extAssets . '/widget.js', '/* widget */');

        $configStorage = new class implements ConfigStorageInterface {
            /** @var array<string, mixed>|null */
            public ?array $siteSettings = ['theme' => 'theme_a', 'site_name' => 'Alpha Site'];

            public function exists(string $name): bool
            {
                return $name === SiteSettingsSchemaProvider::CONFIG_NAME && $this->siteSettings !== null;
            }

            public function read(string $name): ?array
            {
                return $name === SiteSettingsSchemaProvider::CONFIG_NAME ? $this->siteSettings : null;
            }

            public function write(string $name, array $data): void {}

            public function delete(string $name): void {}

            public function listAll(string $prefix = ''): array
            {
                return [];
            }

            public function readAll(string $prefix = ''): array
            {
                return [];
            }
        };

        $siteModule = new readonly class (
            $configStorage,
            $themeATemplates,
            $themeAAssets,
            $themeBTemplates,
            $themeBAssets,
            $moduleTemplates,
            $extAssets,
        ) implements ModuleInterface {
            public function __construct(
                private ConfigStorageInterface $configStorage,
                private string $themeATemplates,
                private string $themeAAssets,
                private string $themeBTemplates,
                private string $themeBAssets,
                private string $moduleTemplates,
                private string $extAssets,
            ) {}

            public function name(): string
            {
                return 'test.site';
            }

            public function dependencies(): array
            {
                return [ThemeModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $configStorage = $this->configStorage;
                $themeATemplates = $this->themeATemplates;
                $themeAAssets = $this->themeAAssets;
                $themeBTemplates = $this->themeBTemplates;
                $themeBAssets = $this->themeBAssets;
                $moduleTemplates = $this->moduleTemplates;
                $extAssets = $this->extAssets;

                $builder->singleton(ConfigStorageInterface::class, static fn(): ConfigStorageInterface => $configStorage);

                $builder->singleton('test.theme_a', static fn(): SiteThemeInterface => new readonly class ($themeATemplates, $themeAAssets) implements SiteThemeInterface {
                    public function __construct(private string $tDir, private string $aDir) {}

                    public function id(): string
                    {
                        return 'theme_a';
                    }

                    public function label(): string
                    {
                        return 'Theme A';
                    }

                    public function templatePaths(): array
                    {
                        return [$this->tDir];
                    }

                    public function assets(): array
                    {
                        return [
                            'site.css' => ['path' => $this->aDir . '/site.css', 'contentType' => 'text/css; charset=utf-8'],
                            'banner.svg' => ['path' => $this->aDir . '/banner.svg', 'contentType' => 'image/svg+xml'],
                        ];
                    }

                    public function stylesheets(): array
                    {
                        return ['/custom-assets/site.css'];
                    }

                    public function scripts(): array
                    {
                        return [];
                    }

                    public function variables(): array
                    {
                        return ['mood' => 'calm'];
                    }
                }, [SiteThemeInterface::SERVICE_TAG]);

                $builder->singleton('test.theme_b', static fn(): SiteThemeInterface => new readonly class ($themeBTemplates, $themeBAssets) implements SiteThemeInterface {
                    public function __construct(private string $tDir, private string $aDir) {}

                    public function id(): string
                    {
                        return 'theme_b';
                    }

                    public function label(): string
                    {
                        return 'Theme B';
                    }

                    public function templatePaths(): array
                    {
                        return [$this->tDir];
                    }

                    public function assets(): array
                    {
                        return [
                            'site.css' => ['path' => $this->aDir . '/site.css', 'contentType' => 'text/css; charset=utf-8'],
                        ];
                    }

                    public function stylesheets(): array
                    {
                        return ['/custom-assets/site.css'];
                    }

                    public function scripts(): array
                    {
                        return [];
                    }

                    public function variables(): array
                    {
                        return ['mood' => 'bold'];
                    }
                }, [SiteThemeInterface::SERVICE_TAG]);

                $builder->singleton('test.ns', static fn(): SiteTemplateNamespaceProviderInterface => new readonly class ($moduleTemplates) implements SiteTemplateNamespaceProviderInterface {
                    public function __construct(private string $dir) {}

                    public function namespaces(): array
                    {
                        return ['widgets' => $this->dir];
                    }
                }, [SiteTemplateNamespaceProviderInterface::SERVICE_TAG]);

                $builder->singleton('test.ext_assets', static fn(): SiteAssetProviderInterface => new readonly class ($extAssets) implements SiteAssetProviderInterface {
                    public function __construct(private string $dir) {}

                    public function namespace(): string
                    {
                        return 'widgets';
                    }

                    public function assets(): array
                    {
                        return [
                            'widget.js' => ['path' => $this->dir . '/widget.js', 'contentType' => 'application/javascript; charset=utf-8'],
                        ];
                    }

                    public function stylesheets(): array
                    {
                        return ['/custom-assets/ext/widgets/widget.css'];
                    }

                    public function scripts(): array
                    {
                        return ['/custom-assets/ext/widgets/widget.js'];
                    }

                    public function pathPrefixes(): array
                    {
                        return ['/home'];
                    }
                }, [SiteAssetProviderInterface::SERVICE_TAG]);

                $builder->singleton('test.filters', static fn(): TemplateFilterProviderInterface => new class implements TemplateFilterProviderInterface {
                    public function filters(): array
                    {
                        return [
                            new TemplateFilterDefinition(
                                name: 'site_shout',
                                callable: static fn(string $v): string => strtoupper($v) . '!',
                                scopes: ['site'],
                            ),
                            new TemplateFilterDefinition(
                                name: 'admin_secret',
                                callable: static fn(string $v): string => $v,
                                scopes: ['admin'],
                            ),
                        ];
                    }
                }, [TemplateFilterProviderInterface::SERVICE_TAG]);
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([
            new RoutingModule(),
            new ThemeModule(
                siteTemplateOverridePaths: [$siteOverrides],
                siteAssetsOverrideDir: $assetOverrides,
                siteAssetsUrlPrefix: '/custom-assets/',
            ),
            $siteModule,
        ]);
        $kernel->boot();

        $container = $kernel->container();
        $httpKernel = $container->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);
        $responder = $container->get(HtmlResponderInterface::class);
        self::assertInstanceOf(HtmlResponderInterface::class, $responder);
        $psr17 = new Psr17Factory();

        // Render Theme A with site_shout filter and path-scoped extension stylesheet
        $respA = $responder->html('home.html.twig', currentPath: '/home');
        self::assertSame(200, $respA->getStatusCode());
        self::assertSame(
            'A:Alpha Site:HI!:/custom-assets/site.css,/custom-assets/ext/widgets/widget.css',
            (string) $respA->getBody(),
        );

        // Render namespaced module template
        $boxResp = $responder->html('@widgets/box.html.twig', ['title' => 'News']);
        self::assertSame('BOX:News', (string) $boxResp->getBody());

        // Project asset override beats theme_a site.css (default debug: false => public, max-age=3600)
        $cssResp = $httpKernel->handle($psr17->createServerRequest('GET', '/custom-assets/site.css'));
        self::assertSame(200, $cssResp->getStatusCode());
        self::assertSame('nosniff', $cssResp->getHeaderLine('X-Content-Type-Options'));
        self::assertSame(StaticAssetResponder::ASSET_CACHE_CONTROL, $cssResp->getHeaderLine('Cache-Control'));
        self::assertFalse($cssResp->hasHeader('Content-Security-Policy'));
        self::assertSame('/* project override */', (string) $cssResp->getBody());

        // Non-overridden theme_a asset served directly
        $svgResp = $httpKernel->handle($psr17->createServerRequest('GET', '/custom-assets/banner.svg'));
        self::assertSame(200, $svgResp->getStatusCode());
        self::assertSame('image/svg+xml', $svgResp->getHeaderLine('Content-Type'));
        self::assertSame(StaticAssetResponder::ASSET_CACHE_CONTROL, $svgResp->getHeaderLine('Cache-Control'));
        self::assertSame(
            StaticAssetResponder::SVG_CONTENT_SECURITY_POLICY,
            $svgResp->getHeaderLine('Content-Security-Policy'),
        );
        self::assertSame('<svg id="a"/>', (string) $svgResp->getBody());

        // Extension asset served
        $jsResp = $httpKernel->handle($psr17->createServerRequest('GET', '/custom-assets/ext/widgets/widget.js'));
        self::assertSame(200, $jsResp->getStatusCode());
        self::assertSame(StaticAssetResponder::ASSET_CACHE_CONTROL, $jsResp->getHeaderLine('Cache-Control'));
        self::assertFalse($jsResp->hasHeader('Content-Security-Policy'));
        self::assertSame('/* widget */', (string) $jsResp->getBody());

        // Live theme switch to theme_b takes effect immediately on both HTML and assets
        $configStorage->siteSettings = ['theme' => 'theme_b', 'site_name' => 'Beta Site'];
        $respB = $responder->html('home.html.twig');
        self::assertSame('B:Beta Site:bold', (string) $respB->getBody());

        // banner.svg no longer exists on theme_b -> 404
        $svgAfterSwitch = $httpKernel->handle($psr17->createServerRequest('GET', '/custom-assets/banner.svg'));
        self::assertSame(404, $svgAfterSwitch->getStatusCode());
    }

    public function testThemeModuleWiresDebugFlagToStaticAssetResponderAndCurrentPathToTemplates(): void
    {
        $themeTemplates = $this->createTempDir();
        $themeAssets = $this->createTempDir();
        $extAssets = $this->createTempDir();

        file_put_contents($themeTemplates . '/page.html.twig', 'current={{ current_path }}');
        file_put_contents($themeAssets . '/site.css', '/* css */');
        file_put_contents($themeAssets . '/logo.svg', '<svg/>');
        file_put_contents($extAssets . '/widget.js', '/* js */');

        $fixtureModule = new readonly class ($themeTemplates, $themeAssets, $extAssets) implements ModuleInterface {
            public function __construct(
                private string $themeTemplates,
                private string $themeAssets,
                private string $extAssets,
            ) {}

            public function name(): string
            {
                return 'test.debug_assets';
            }

            public function dependencies(): array
            {
                return [ThemeModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $tDir = $this->themeTemplates;
                $aDir = $this->themeAssets;
                $eDir = $this->extAssets;

                $builder->singleton('test.debug_theme', static fn(): SiteThemeInterface => new readonly class ($tDir, $aDir) implements SiteThemeInterface {
                    public function __construct(private string $tDir, private string $aDir) {}

                    public function id(): string
                    {
                        return 'debug_theme';
                    }

                    public function label(): string
                    {
                        return 'Debug Theme';
                    }

                    public function templatePaths(): array
                    {
                        return [$this->tDir];
                    }

                    public function assets(): array
                    {
                        return [
                            'site.css' => ['path' => $this->aDir . '/site.css', 'contentType' => 'text/css; charset=utf-8'],
                            'logo.svg' => ['path' => $this->aDir . '/logo.svg', 'contentType' => 'image/svg+xml'],
                        ];
                    }

                    public function stylesheets(): array
                    {
                        return ['/theme/assets/site.css'];
                    }

                    public function scripts(): array
                    {
                        return [];
                    }

                    public function variables(): array
                    {
                        return [];
                    }
                }, [SiteThemeInterface::SERVICE_TAG]);

                $builder->singleton('test.debug_ext', static fn(): SiteAssetProviderInterface => new readonly class ($eDir) implements SiteAssetProviderInterface {
                    public function __construct(private string $eDir) {}

                    public function namespace(): string
                    {
                        return 'widgets';
                    }

                    public function assets(): array
                    {
                        return [
                            'widget.js' => ['path' => $this->eDir . '/widget.js', 'contentType' => 'application/javascript; charset=utf-8'],
                        ];
                    }

                    public function stylesheets(): array
                    {
                        return [];
                    }

                    public function scripts(): array
                    {
                        return [];
                    }

                    public function pathPrefixes(): array
                    {
                        return [];
                    }
                }, [SiteAssetProviderInterface::SERVICE_TAG]);
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([
            new RoutingModule(),
            new ThemeModule(debug: true),
            $fixtureModule,
        ]);
        $kernel->boot();

        $container = $kernel->container();
        $httpKernel = $container->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);
        $htmlResponder = $container->get(HtmlResponderInterface::class);
        self::assertInstanceOf(HtmlResponderInterface::class, $htmlResponder);
        $psr17 = new Psr17Factory();

        // current_path works end-to-end through ThemeModule
        $htmlResp = $htmlResponder->html('page.html.twig', currentPath: '/species');
        self::assertSame(200, $htmlResp->getStatusCode());
        self::assertSame('current=/species', (string) $htmlResp->getBody());

        // Theme CSS & SVG assets use Cache-Control: no-cache while preserving security headers
        $cssResp = $httpKernel->handle($psr17->createServerRequest('GET', '/theme/assets/site.css'));
        self::assertSame(200, $cssResp->getStatusCode());
        self::assertSame('no-cache', $cssResp->getHeaderLine('Cache-Control'));
        self::assertSame('nosniff', $cssResp->getHeaderLine('X-Content-Type-Options'));

        $svgResp = $httpKernel->handle($psr17->createServerRequest('GET', '/theme/assets/logo.svg'));
        self::assertSame(200, $svgResp->getStatusCode());
        self::assertSame('no-cache', $svgResp->getHeaderLine('Cache-Control'));
        self::assertSame('nosniff', $svgResp->getHeaderLine('X-Content-Type-Options'));
        self::assertSame(StaticAssetResponder::SVG_CONTENT_SECURITY_POLICY, $svgResp->getHeaderLine('Content-Security-Policy'));

        // Extension asset uses Cache-Control: no-cache while preserving nosniff
        $jsResp = $httpKernel->handle($psr17->createServerRequest('GET', '/theme/assets/ext/widgets/widget.js'));
        self::assertSame(200, $jsResp->getStatusCode());
        self::assertSame('no-cache', $jsResp->getHeaderLine('Cache-Control'));
        self::assertSame('nosniff', $jsResp->getHeaderLine('X-Content-Type-Options'));

        // 404 still returns no-store
        $missingResp = $httpKernel->handle($psr17->createServerRequest('GET', '/theme/assets/missing.css'));
        self::assertSame(404, $missingResp->getStatusCode());
        self::assertSame('no-store', $missingResp->getHeaderLine('Cache-Control'));
        self::assertSame('nosniff', $missingResp->getHeaderLine('X-Content-Type-Options'));
    }

    public function testBuiltInMarkdownFilterWorksOutOfTheBoxWhilePreservingGlobalAutoescape(): void
    {
        $themeTemplates = $this->createTempDir();
        file_put_contents(
            $themeTemplates . '/article.html.twig',
            '<div class="rendered">{{ content|markdown }}</div><div class="raw">{{ content }}</div><div class="empty">{{ missing|markdown }}</div>',
        );

        $siteThemeModule = new readonly class ($themeTemplates) implements ModuleInterface {
            public function __construct(private string $themeTemplates) {}

            public function name(): string
            {
                return 'test.markdown_theme';
            }

            public function dependencies(): array
            {
                return [ThemeModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $tDir = $this->themeTemplates;

                $builder->singleton('test.md_theme', static fn(): SiteThemeInterface => new readonly class ($tDir) implements SiteThemeInterface {
                    public function __construct(private string $tDir) {}

                    public function id(): string
                    {
                        return 'md_theme';
                    }

                    public function label(): string
                    {
                        return 'Markdown Theme';
                    }

                    public function templatePaths(): array
                    {
                        return [$this->tDir];
                    }

                    public function assets(): array
                    {
                        return [];
                    }

                    public function stylesheets(): array
                    {
                        return [];
                    }

                    public function scripts(): array
                    {
                        return [];
                    }

                    public function variables(): array
                    {
                        return [];
                    }
                }, [SiteThemeInterface::SERVICE_TAG]);
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([
            new RoutingModule(),
            new ThemeModule(),
            $siteThemeModule,
        ]);
        $kernel->boot();

        $responder = $kernel->container()->get(HtmlResponderInterface::class);
        self::assertInstanceOf(HtmlResponderInterface::class, $responder);

        $response = $responder->html('article.html.twig', [
            'content' => "**Hello** <script>alert(1)</script> [bad](javascript:alert(1)) [good](https://example.com)",
            'missing' => null,
        ]);

        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getBody();

        // Markdown filter outputs safe HTML, stripping raw <script> tags and neutralizing javascript: links
        self::assertStringContainsString(
            "<div class=\"rendered\"><p><strong>Hello</strong> alert(1) bad <a href=\"https://example.com\">good</a></p>\n</div>",
            $html,
        );
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('href="javascript:', $html);

        // Plain {{ content }} remains strictly HTML auto-escaped
        self::assertStringContainsString(
            '<div class="raw">**Hello** &lt;script&gt;alert(1)&lt;/script&gt; [bad](javascript:alert(1)) [good](https://example.com)</div>',
            $html,
        );

        // Null input coerces to empty string cleanly
        self::assertStringContainsString('<div class="empty"></div>', $html);
    }

    public function testThemeRouteProviderRejectsInvalidPrefix(): void
    {
        $psr17 = new Psr17Factory();
        $responder = new StaticAssetResponder($psr17, $psr17);
        /** @var ThemeRegistry<SiteThemeInterface> $registry */
        $registry = new ThemeRegistry();
        $assets = new AssetRegistry();
        $resolver = new SiteSettingsResolver($registry);

        $this->expectException(ThemeException::class);
        $this->expectExceptionMessage('Invalid site assets URL prefix');

        new ThemeRouteProvider($responder, $registry, $assets, $resolver, assetsUrlPrefix: '/');
    }

    public function testInvalidTaggedServicesThrowThemeException(): void
    {
        $badTags = [
            [SiteThemeInterface::SERVICE_TAG, ThemeModule::SITE_THEME_REGISTRY_SERVICE],
            [SiteAssetProviderInterface::SERVICE_TAG, ThemeModule::SITE_ASSET_REGISTRY_SERVICE],
            [SiteTemplateNamespaceProviderInterface::SERVICE_TAG, ThemeModule::SITE_RENDERER_SERVICE],
            [TemplateFilterProviderInterface::SERVICE_TAG, ThemeModule::SITE_RENDERER_SERVICE],
        ];

        foreach ($badTags as [$tag, $serviceId]) {
            $badModule = new readonly class ($tag) implements ModuleInterface {
                public function __construct(private string $tag) {}

                public function name(): string
                {
                    return 'test.bad';
                }

                public function dependencies(): array
                {
                    return [ThemeModule::NAME];
                }

                public function register(ContainerBuilderInterface $builder): void
                {
                    $builder->singleton('bad.svc', static fn(): stdClass => new stdClass(), [$this->tag]);
                }

                public function boot(ContainerInterface $container): void {}
            };

            $kernel = new Kernel([
                new RoutingModule(),
                new ThemeModule(),
                $badModule,
            ]);
            $kernel->boot();

            try {
                $kernel->container()->get($serviceId);
                self::fail(sprintf('Expected ContainerException wrapping ThemeException for bad tagged service on "%s".', $tag));
            } catch (ContainerException $exception) {
                self::assertInstanceOf(ThemeException::class, $exception->getPrevious());
                self::assertStringContainsString(
                    sprintf('Service tagged "%s" must implement', $tag),
                    $exception->getPrevious()->getMessage(),
                );
            }
        }
    }

    private function createTempDir(): string
    {
        $dir = sys_get_temp_dir() . '/phrame-theme-mod-' . bin2hex(random_bytes(6));
        mkdir($dir, 0o777, true);
        $this->tempDirs[] = $dir;

        return $dir;
    }

    private static function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $item) {
            if (!$item instanceof SplFileInfo) {
                continue;
            }

            $path = $item->getPathname();
            if ($item->isLink() || $item->isFile()) {
                unlink($path);
            } elseif ($item->isDir()) {
                rmdir($path);
            }
        }

        rmdir($dir);
    }
}
