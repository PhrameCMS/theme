<?php

declare(strict_types=1);

namespace PhrameCms\Theme\Bridge;

use PhrameCms\Theme\Contract\TemplateFilterDefinition;
use PhrameCms\Theme\Contract\TemplateFilterProviderInterface;

/**
 * Built-in template filter provider registering the XSS-hardened `markdown` filter.
 */
final readonly class MarkdownFilterProvider implements TemplateFilterProviderInterface
{
    public const string FILTER_NAME = 'markdown';

    public function __construct(
        private CommonMarkRenderer $renderer = new CommonMarkRenderer(),
    ) {}

    /**
     * @return list<TemplateFilterDefinition>
     */
    public function filters(): array
    {
        return [
            new TemplateFilterDefinition(
                name: self::FILTER_NAME,
                callable: $this->renderer->render(...),
                isSafeHtml: true,
                scopes: [],
            ),
        ];
    }
}
