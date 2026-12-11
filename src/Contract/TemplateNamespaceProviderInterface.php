<?php

declare(strict_types=1);

namespace PhrameCms\Theme\Contract;

interface TemplateNamespaceProviderInterface
{
    /**
     * Map of template namespace name (without '@') => absolute template directory path.
     *
     * @return array<string, string>
     */
    public function namespaces(): array;
}
