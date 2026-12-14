<?php

declare(strict_types=1);

namespace PhrameCms\Theme;

use PhrameCms\Config\Contract\ConfigSchemaProviderInterface;
use PhrameCms\Config\Contract\ConfigStorageInterface;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\TaggedContainerInterface;
use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\Theme\Asset\AssetRegistry;
use PhrameCms\Theme\Bridge\CommonMarkRenderer;
use PhrameCms\Theme\Bridge\MarkdownFilterProvider;
use PhrameCms\Theme\Bridge\TwigTemplateRenderer;
use PhrameCms\Theme\Config\SiteSettingsResolver;
use PhrameCms\Theme\Config\SiteSettingsSchemaProvider;
use PhrameCms\Theme\Contract\HtmlResponderInterface;
use PhrameCms\Theme\Contract\SiteAssetProviderInterface;
use PhrameCms\Theme\Contract\SiteTemplateNamespaceProviderInterface;
use PhrameCms\Theme\Contract\SiteThemeInterface;
use PhrameCms\Theme\Contract\TemplateFilterProviderInterface;
use PhrameCms\Theme\Contract\TemplateRendererInterface;
use PhrameCms\Theme\Contract\ThemeAwareTemplateRendererInterface;
use PhrameCms\Theme\Exception\ThemeException;
use PhrameCms\Theme\Http\HtmlResponder;
use PhrameCms\Theme\Http\StaticAssetResponder;
use PhrameCms\Theme\Routing\ThemeRouteProvider;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

final readonly class ThemeModule implements ModuleInterface
{
    public const string NAME = 'phrame.theme';
    public const string SITE_THEME_REGISTRY_SERVICE = 'phrame.theme.site_theme_registry';
    public const string SITE_ASSET_REGISTRY_SERVICE = 'phrame.theme.site_asset_registry';
    public const string SITE_RENDERER_SERVICE = 'phrame.theme.site_template_renderer';
    public const string DEFAULT_SITE_NAME = 'PhrameCMS';
    public const string DEFAULT_SITE_ASSETS_PREFIX = '/theme/assets';

    /**
     * @param list<string> $siteTemplateOverridePaths
     */
    public function __construct(
        private array $siteTemplateOverridePaths = [],
        private ?string $siteAssetsOverrideDir = null,
        private ?string $cacheDir = null,
        private bool $debug = false,
        private ?string $defaultSiteTheme = null,
        private string $defaultSiteName = self::DEFAULT_SITE_NAME,
        private string $siteAssetsUrlPrefix = self::DEFAULT_SITE_ASSETS_PREFIX,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * @return list<string>
     */
    public function dependencies(): array
    {
        return [RoutingModule::NAME];
    }

    public function register(ContainerBuilderInterface $builder): void
    {
        $siteTemplateOverridePaths = $this->siteTemplateOverridePaths;
        $siteAssetsOverrideDir = $this->siteAssetsOverrideDir;
        $cacheDir = $this->cacheDir;
        $debug = $this->debug;
        $defaultSiteTheme = $this->defaultSiteTheme;
        $defaultSiteName = $this->defaultSiteName;
        $siteAssetsUrlPrefix = $this->siteAssetsUrlPrefix;

        $builder->singleton(
            self::SITE_THEME_REGISTRY_SERVICE,
            static function (ContainerInterface $container): ThemeRegistry {
                $themes = [];

                if ($container instanceof TaggedContainerInterface) {
                    foreach ($container->tagged(SiteThemeInterface::SERVICE_TAG) as $theme) {
                        if (!$theme instanceof SiteThemeInterface) {
                            throw new ThemeException(sprintf(
                                'Service tagged "%s" must implement %s, got %s.',
                                SiteThemeInterface::SERVICE_TAG,
                                SiteThemeInterface::class,
                                get_debug_type($theme),
                            ));
                        }

                        $themes[] = $theme;
                    }
                }

                return new ThemeRegistry($themes, fallbackTheme: null);
            },
        );

        if (interface_exists(ConfigSchemaProviderInterface::class)) {
            $builder->singleton(
                SiteSettingsSchemaProvider::class,
                static fn(): SiteSettingsSchemaProvider => new SiteSettingsSchemaProvider(),
                [ConfigSchemaProviderInterface::SERVICE_TAG],
            );
        }

        $builder->singleton(
            SiteSettingsResolver::class,
            static function (ContainerInterface $container) use ($defaultSiteTheme, $defaultSiteName): SiteSettingsResolver {
                /** @var ThemeRegistry<SiteThemeInterface> $registry */
                $registry = self::resolveTyped($container, self::SITE_THEME_REGISTRY_SERVICE, ThemeRegistry::class);

                $configStorage = interface_exists(ConfigStorageInterface::class)
                    && $container->has(ConfigStorageInterface::class)
                    ? self::resolveTyped($container, ConfigStorageInterface::class, ConfigStorageInterface::class)
                    : null;

                return new SiteSettingsResolver(
                    themeRegistry: $registry,
                    configStorage: $configStorage,
                    defaultTheme: $defaultSiteTheme,
                    defaultSiteName: $defaultSiteName,
                );
            },
        );

        $builder->singleton(
            self::SITE_ASSET_REGISTRY_SERVICE,
            static function (ContainerInterface $container): AssetRegistry {
                $providers = [];

                if ($container instanceof TaggedContainerInterface) {
                    foreach ($container->tagged(SiteAssetProviderInterface::SERVICE_TAG) as $provider) {
                        if (!$provider instanceof SiteAssetProviderInterface) {
                            throw new ThemeException(sprintf(
                                'Service tagged "%s" must implement %s, got %s.',
                                SiteAssetProviderInterface::SERVICE_TAG,
                                SiteAssetProviderInterface::class,
                                get_debug_type($provider),
                            ));
                        }

                        $providers[] = $provider;
                    }
                }

                return new AssetRegistry($providers);
            },
        );

        $builder->singleton(
            CommonMarkRenderer::class,
            static fn(): CommonMarkRenderer => new CommonMarkRenderer(),
        );

        $builder->singleton(
            MarkdownFilterProvider::class,
            static fn(ContainerInterface $container): MarkdownFilterProvider => new MarkdownFilterProvider(
                renderer: self::resolveTyped($container, CommonMarkRenderer::class, CommonMarkRenderer::class),
            ),
            [TemplateFilterProviderInterface::SERVICE_TAG],
        );

        $builder->singleton(
            self::SITE_RENDERER_SERVICE,
            static function (ContainerInterface $container) use (
                $siteTemplateOverridePaths,
                $cacheDir,
                $debug,
            ): TwigTemplateRenderer {
                $namespaceProviders = [];
                $filterProviders = [];

                if ($container instanceof TaggedContainerInterface) {
                    foreach ($container->tagged(SiteTemplateNamespaceProviderInterface::SERVICE_TAG) as $provider) {
                        if (!$provider instanceof SiteTemplateNamespaceProviderInterface) {
                            throw new ThemeException(sprintf(
                                'Service tagged "%s" must implement %s, got %s.',
                                SiteTemplateNamespaceProviderInterface::SERVICE_TAG,
                                SiteTemplateNamespaceProviderInterface::class,
                                get_debug_type($provider),
                            ));
                        }

                        $namespaceProviders[] = $provider;
                    }

                    foreach ($container->tagged(TemplateFilterProviderInterface::SERVICE_TAG) as $provider) {
                        if (!$provider instanceof TemplateFilterProviderInterface) {
                            throw new ThemeException(sprintf(
                                'Service tagged "%s" must implement %s, got %s.',
                                TemplateFilterProviderInterface::SERVICE_TAG,
                                TemplateFilterProviderInterface::class,
                                get_debug_type($provider),
                            ));
                        }

                        $filterProviders[] = $provider;
                    }
                }

                $settingsResolver = self::resolveTyped($container, SiteSettingsResolver::class, SiteSettingsResolver::class);

                return new TwigTemplateRenderer(
                    cacheDir: $cacheDir,
                    debug: $debug,
                    baseTemplatesDir: null,
                    baseNamespace: null,
                    scope: TwigTemplateRenderer::DEFAULT_SCOPE,
                    activeThemePathsResolver: static fn(): array => $settingsResolver->activeTheme()?->templatePaths() ?? [],
                    namespaceProviders: $namespaceProviders,
                    projectOverridePaths: $siteTemplateOverridePaths,
                    filterProviders: $filterProviders,
                );
            },
        );

        $builder->alias(TemplateRendererInterface::class, self::SITE_RENDERER_SERVICE);
        $builder->alias(ThemeAwareTemplateRendererInterface::class, self::SITE_RENDERER_SERVICE);

        $builder->singleton(
            StaticAssetResponder::class,
            static fn(ContainerInterface $container): StaticAssetResponder => new StaticAssetResponder(
                responseFactory: self::resolveTyped($container, ResponseFactoryInterface::class, ResponseFactoryInterface::class),
                streamFactory: self::resolveTyped($container, StreamFactoryInterface::class, StreamFactoryInterface::class),
                debug: $debug,
            ),
        );

        $builder->singleton(
            ThemeRouteProvider::class,
            static function (ContainerInterface $container) use ($siteAssetsOverrideDir, $siteAssetsUrlPrefix): ThemeRouteProvider {
                /** @var ThemeRegistry<SiteThemeInterface> $siteThemeRegistry */
                $siteThemeRegistry = self::resolveTyped($container, self::SITE_THEME_REGISTRY_SERVICE, ThemeRegistry::class);

                return new ThemeRouteProvider(
                    assetResponder: self::resolveTyped($container, StaticAssetResponder::class, StaticAssetResponder::class),
                    siteThemeRegistry: $siteThemeRegistry,
                    siteAssetRegistry: self::resolveTyped($container, self::SITE_ASSET_REGISTRY_SERVICE, AssetRegistry::class),
                    settingsResolver: self::resolveTyped($container, SiteSettingsResolver::class, SiteSettingsResolver::class),
                    siteAssetsOverrideDir: $siteAssetsOverrideDir,
                    assetsUrlPrefix: $siteAssetsUrlPrefix,
                );
            },
            [RouteProviderInterface::SERVICE_TAG],
        );

        $builder->singleton(
            HtmlResponder::class,
            static fn(ContainerInterface $container): HtmlResponder => new HtmlResponder(
                renderer: self::resolveTyped($container, self::SITE_RENDERER_SERVICE, ThemeAwareTemplateRendererInterface::class),
                responseFactory: self::resolveTyped($container, ResponseFactoryInterface::class, ResponseFactoryInterface::class),
                streamFactory: self::resolveTyped($container, StreamFactoryInterface::class, StreamFactoryInterface::class),
                settingsResolver: self::resolveTyped($container, SiteSettingsResolver::class, SiteSettingsResolver::class),
                assetRegistry: self::resolveTyped($container, self::SITE_ASSET_REGISTRY_SERVICE, AssetRegistry::class),
                defaultSiteName: $defaultSiteName,
            ),
        );
        $builder->alias(HtmlResponderInterface::class, HtmlResponder::class);
    }

    public function boot(ContainerInterface $container): void {}

    /**
     * @template T of object
     *
     * @param class-string<T> $expectedClass
     *
     * @return T
     *
     * @throws ThemeException
     */
    private static function resolveTyped(ContainerInterface $container, string $serviceId, string $expectedClass): object
    {
        $service = $container->get($serviceId);

        if (!$service instanceof $expectedClass) {
            throw new ThemeException(sprintf(
                'Service "%s" must be an instance of %s, got %s.',
                $serviceId,
                $expectedClass,
                get_debug_type($service),
            ));
        }

        return $service;
    }
}
