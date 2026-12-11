<?php

declare(strict_types=1);

namespace PhrameCms\Theme\Config;

use PhrameCms\Config\Contract\ConfigStorageInterface;
use PhrameCms\Theme\Contract\SiteThemeInterface;
use PhrameCms\Theme\ThemeModule;
use PhrameCms\Theme\ThemeRegistry;
use Throwable;

final readonly class SiteSettingsResolver
{
    private ?string $defaultTheme;
    private string $defaultSiteName;

    /**
     * @param ThemeRegistry<SiteThemeInterface> $themeRegistry
     */
    public function __construct(
        private ThemeRegistry $themeRegistry,
        private ?ConfigStorageInterface $configStorage = null,
        ?string $defaultTheme = null,
        string $defaultSiteName = ThemeModule::DEFAULT_SITE_NAME,
    ) {
        $trimmedTheme = $defaultTheme !== null ? trim($defaultTheme) : '';
        $this->defaultTheme = $trimmedTheme !== '' ? $trimmedTheme : null;

        $trimmedSiteName = trim($defaultSiteName);
        $this->defaultSiteName = $trimmedSiteName !== '' ? $trimmedSiteName : ThemeModule::DEFAULT_SITE_NAME;
    }

    public function settings(): SiteSettings
    {
        if ($this->configStorage === null) {
            return $this->fallbackSettings();
        }

        try {
            $stored = $this->configStorage->read(SiteSettingsSchemaProvider::CONFIG_NAME);
        } catch (Throwable) {
            return $this->fallbackSettings();
        }

        if ($stored === null) {
            return $this->fallbackSettings();
        }

        $theme = is_string($stored['theme'] ?? null) && trim($stored['theme']) !== ''
            ? trim($stored['theme'])
            : $this->defaultTheme;

        $siteName = is_string($stored['site_name'] ?? null) && trim($stored['site_name']) !== ''
            ? trim($stored['site_name'])
            : $this->defaultSiteName;

        return new SiteSettings(
            theme: $theme,
            siteName: $siteName,
        );
    }

    public function resolveTheme(SiteSettings $settings): ?SiteThemeInterface
    {
        return $this->themeRegistry->resolve($settings->theme);
    }

    public function activeTheme(): ?SiteThemeInterface
    {
        return $this->resolveTheme($this->settings());
    }

    public function siteName(): string
    {
        return $this->settings()->siteName;
    }

    private function fallbackSettings(): SiteSettings
    {
        return new SiteSettings(
            theme: $this->defaultTheme,
            siteName: $this->defaultSiteName,
        );
    }
}
