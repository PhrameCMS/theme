<?php

declare(strict_types=1);

namespace PhrameCms\Theme\Config;

use PhrameCms\Theme\ThemeModule;

final readonly class SiteSettings
{
    public function __construct(
        public ?string $theme = null,
        public string $siteName = ThemeModule::DEFAULT_SITE_NAME,
    ) {}
}
