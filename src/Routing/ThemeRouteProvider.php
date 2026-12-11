<?php

declare(strict_types=1);

namespace PhrameCms\Theme\Routing;

use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\Route;
use PhrameCms\Routing\RouteCollection;
use PhrameCms\Theme\Asset\AssetRegistry;
use PhrameCms\Theme\Config\SiteSettingsResolver;
use PhrameCms\Theme\Contract\SiteThemeInterface;
use PhrameCms\Theme\Exception\ThemeException;
use PhrameCms\Theme\Http\StaticAssetResponder;
use PhrameCms\Theme\ThemeModule;
use PhrameCms\Theme\ThemeRegistry;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Registers public static asset routes (`theme.assets` and `theme.assets.ext`)
 * ONLY when at least one {@see SiteThemeInterface} or site asset provider is registered.
 *
 * Headless deployments expose zero `/theme/assets/*` endpoints.
 */
final readonly class ThemeRouteProvider implements RouteProviderInterface
{
    private const string PREFIX_PATTERN = '/\A\/(?![\/\\\\])[^\x00-\x1F\x7F]+\z/';

    private string $assetsUrlPrefix;

    /**
     * @param ThemeRegistry<SiteThemeInterface> $siteThemeRegistry
     *
     * @throws ThemeException
     */
    public function __construct(
        private StaticAssetResponder $assetResponder,
        private ThemeRegistry $siteThemeRegistry,
        private AssetRegistry $siteAssetRegistry,
        private SiteSettingsResolver $settingsResolver,
        private ?string $siteAssetsOverrideDir = null,
        string $assetsUrlPrefix = ThemeModule::DEFAULT_SITE_ASSETS_PREFIX,
    ) {
        $normalized = rtrim($assetsUrlPrefix, '/');
        if (preg_match(self::PREFIX_PATTERN, $normalized) !== 1) {
            throw new ThemeException(sprintf(
                'Invalid site assets URL prefix "%s": must be a non-root same-origin path starting with "/".',
                $assetsUrlPrefix,
            ));
        }

        $this->assetsUrlPrefix = $normalized;
    }

    public function registerRoutes(RouteCollection $routes): void
    {
        if ($this->siteThemeRegistry->isEmpty() && $this->siteAssetRegistry->namespaces() === []) {
            return;
        }

        $routes->add(new Route(
            name: 'theme.assets',
            methods: ['GET'],
            path: $this->assetsUrlPrefix . '/{file}',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->assetResponder->serveThemeAsset(
                request: $request,
                activeTheme: $this->settingsResolver->activeTheme(),
                fallbackAssets: [],
                overrideDirectory: $this->siteAssetsOverrideDir,
            ),
            meta: ['public' => true],
        ));

        $routes->add(new Route(
            name: 'theme.assets.ext',
            methods: ['GET'],
            path: $this->assetsUrlPrefix . '/ext/{namespace}/{file}',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->assetResponder->serveExtensionAsset(
                request: $request,
                assetRegistry: $this->siteAssetRegistry,
            ),
            meta: ['public' => true],
        ));
    }
}
