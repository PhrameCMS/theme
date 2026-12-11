<?php

declare(strict_types=1);

namespace PhrameCms\Theme\Contract;

interface SiteTemplateNamespaceProviderInterface extends TemplateNamespaceProviderInterface
{
    public const string SERVICE_TAG = 'phrame.site_template_namespace';
}
