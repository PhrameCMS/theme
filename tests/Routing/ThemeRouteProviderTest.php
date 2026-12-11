<?php

declare(strict_types=1);

namespace PhrameCms\Theme\Tests\Routing;

use Nyholm\Psr7\Factory\Psr17Factory;
use PhrameCms\Routing\RouteCollection;
use PhrameCms\Theme\Asset\AssetRegistry;
use PhrameCms\Theme\Config\SiteSettingsResolver;
use PhrameCms\Theme\Contract\SiteAssetProviderInterface;
use PhrameCms\Theme\Contract\SiteThemeInterface;
use PhrameCms\Theme\Exception\ThemeException;
use PhrameCms\Theme\Http\StaticAssetResponder;
use PhrameCms\Theme\Routing\ThemeRouteProvider;
use PhrameCms\Theme\ThemeRegistry;
use PHPUnit\Framework\TestCase;

final class ThemeRouteProviderTest extends TestCase
{
    private StaticAssetResponder $assetResponder;

    protected function setUp(): void
    {
        $psr17 = new Psr17Factory();
        $this->assetResponder = new StaticAssetResponder($psr17, $psr17);
    }

    public function testRegistersZeroRoutesWhenHeadless(): void
    {
        /** @var ThemeRegistry<SiteThemeInterface> $themeRegistry */
        $themeRegistry = new ThemeRegistry();
        $assetRegistry = new AssetRegistry();
        $resolver = new SiteSettingsResolver($themeRegistry);

        $provider = new ThemeRouteProvider(
            assetResponder: $this->assetResponder,
            siteThemeRegistry: $themeRegistry,
            siteAssetRegistry: $assetRegistry,
            settingsResolver: $resolver,
        );

        $routes = new RouteCollection();
        $provider->registerRoutes($routes);

        self::assertSame([], $routes->all());
    }

    public function testRegistersPublicAssetRoutesWhenSiteThemeExistsWithoutAssetProviders(): void
    {
        $theme = new class implements SiteThemeInterface {
            public function id(): string
            {
                return 'canine';
            }

            public function label(): string
            {
                return 'Canine';
            }

            public function templatePaths(): array
            {
                return [];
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
        };

        $themeRegistry = new ThemeRegistry([$theme]);
        $assetRegistry = new AssetRegistry();
        $resolver = new SiteSettingsResolver($themeRegistry);

        $provider = new ThemeRouteProvider(
            assetResponder: $this->assetResponder,
            siteThemeRegistry: $themeRegistry,
            siteAssetRegistry: $assetRegistry,
            settingsResolver: $resolver,
        );

        $routes = new RouteCollection();
        $provider->registerRoutes($routes);

        $all = $routes->all();
        self::assertCount(2, $all);

        self::assertSame('theme.assets', $all[0]->name);
        self::assertSame(['GET'], $all[0]->methods);
        self::assertSame('/theme/assets/{file}', $all[0]->path);
        self::assertSame(['public' => true], $all[0]->meta);

        self::assertSame('theme.assets.ext', $all[1]->name);
        self::assertSame(['GET'], $all[1]->methods);
        self::assertSame('/theme/assets/ext/{namespace}/{file}', $all[1]->path);
        self::assertSame(['public' => true], $all[1]->meta);
    }

    public function testRegistersPublicAssetRoutesWhenAssetProviderExistsWithoutSiteThemes(): void
    {
        /** @var ThemeRegistry<SiteThemeInterface> $themeRegistry */
        $themeRegistry = new ThemeRegistry();
        $assetProvider = new class implements SiteAssetProviderInterface {
            public function namespace(): string
            {
                return 'widgets';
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

            public function pathPrefixes(): array
            {
                return [];
            }
        };

        $assetRegistry = new AssetRegistry([$assetProvider]);
        $resolver = new SiteSettingsResolver($themeRegistry);

        $provider = new ThemeRouteProvider(
            assetResponder: $this->assetResponder,
            siteThemeRegistry: $themeRegistry,
            siteAssetRegistry: $assetRegistry,
            settingsResolver: $resolver,
            assetsUrlPrefix: '/site-assets/',
        );

        $routes = new RouteCollection();
        $provider->registerRoutes($routes);

        $all = $routes->all();
        self::assertCount(2, $all);

        self::assertSame('theme.assets', $all[0]->name);
        self::assertSame(['GET'], $all[0]->methods);
        self::assertSame('/site-assets/{file}', $all[0]->path);
        self::assertSame(['public' => true], $all[0]->meta);

        self::assertSame('theme.assets.ext', $all[1]->name);
        self::assertSame(['GET'], $all[1]->methods);
        self::assertSame('/site-assets/ext/{namespace}/{file}', $all[1]->path);
        self::assertSame(['public' => true], $all[1]->meta);
    }

    public function testRejectsInvalidAssetsUrlPrefixes(): void
    {
        /** @var ThemeRegistry<SiteThemeInterface> $themeRegistry */
        $themeRegistry = new ThemeRegistry();
        $assetRegistry = new AssetRegistry();
        $resolver = new SiteSettingsResolver($themeRegistry);

        foreach (['/', '', '//evil', '/\\evil', 'relative/assets', "/assets\nbad"] as $badPrefix) {
            try {
                new ThemeRouteProvider(
                    assetResponder: $this->assetResponder,
                    siteThemeRegistry: $themeRegistry,
                    siteAssetRegistry: $assetRegistry,
                    settingsResolver: $resolver,
                    assetsUrlPrefix: $badPrefix,
                );
                self::fail(sprintf('Expected ThemeException for prefix "%s".', $badPrefix));
            } catch (ThemeException $exception) {
                self::assertStringContainsString('Invalid site assets URL prefix', $exception->getMessage());
            }
        }
    }
}
