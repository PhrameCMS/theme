<?php

declare(strict_types=1);

namespace PhrameCms\Theme\Contract;

interface SiteAssetProviderInterface extends AssetProviderInterface
{
    public const string SERVICE_TAG = 'phrame.site_asset_provider';
}
