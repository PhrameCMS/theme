<?php

declare(strict_types=1);

namespace PhrameCms\Theme\Contract;

interface TemplateFilterProviderInterface
{
    public const string SERVICE_TAG = 'phrame.template_filter_provider';

    /**
     * @return list<TemplateFilterDefinition>
     */
    public function filters(): array;
}
