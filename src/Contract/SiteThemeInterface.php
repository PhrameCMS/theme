<?php

declare(strict_types=1);

namespace PhrameCms\Theme\Contract;

interface SiteThemeInterface extends ThemeInterface
{
    public const string SERVICE_TAG = 'phrame.site_theme';
}
