<?php

declare(strict_types=1);

namespace PhrameCms\Theme\Contract;

use PhrameCms\Theme\Exception\TemplateException;

interface TemplateRendererInterface
{
    /**
     * @param array<string, mixed> $context
     *
     * @throws TemplateException
     */
    public function render(string $template, array $context = []): string;
}
