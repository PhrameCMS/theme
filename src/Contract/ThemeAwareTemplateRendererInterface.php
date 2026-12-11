<?php

declare(strict_types=1);

namespace PhrameCms\Theme\Contract;

use PhrameCms\Theme\Exception\TemplateException;

interface ThemeAwareTemplateRendererInterface extends TemplateRendererInterface
{
    /**
     * @param array<string, mixed> $context
     * @param list<string> $activeThemePaths
     *
     * @throws TemplateException
     */
    public function renderWithThemePaths(
        string $template,
        array $context = [],
        array $activeThemePaths = [],
    ): string;
}
