<?php

declare(strict_types=1);

namespace PhrameCms\Theme\Contract;

interface AssetProviderInterface
{
    /** Unique lowercase namespace matching `^[a-z][a-z0-9_]*$` (excluding reserved names). */
    public function namespace(): string;

    /**
     * Explicit allowlist of static assets keyed by filename.
     *
     * @return array<string, array{path: string, contentType: string}>
     */
    public function assets(): array;

    /**
     * Ordered list of same-origin stylesheet URLs.
     *
     * @return list<string>
     */
    public function stylesheets(): array;

    /**
     * Ordered list of same-origin script URLs.
     *
     * @return list<string>
     */
    public function scripts(): array;

    /**
     * Optional URL path prefixes restricting where stylesheets/scripts are enqueued.
     * Empty list applies to all paths; `['/']` matches all `'/'`-prefixed paths, including
     * {@see HtmlResponderInterface::html()} and {@see HtmlResponderInterface::notFound()}
     * calls with `$currentPath = null` (which default to `'/'`).
     *
     * @return list<string>
     */
    public function pathPrefixes(): array;
}
