<?php

declare(strict_types=1);

namespace PhrameCms\Theme\Contract;

interface ThemeInterface
{
    /** Strict machine name matching `^[a-z][a-z0-9_]*$`. */
    public function id(): string;

    /** Human-readable display label. */
    public function label(): string;

    /**
     * Ordered template directories for this theme.
     *
     * @return list<string>
     */
    public function templatePaths(): array;

    /**
     * Explicit allowlist of static assets keyed by filename (e.g. `site.css`).
     *
     * @return array<string, array{path: string, contentType: string}>
     */
    public function assets(): array;

    /**
     * Ordered list of same-origin stylesheet URLs rendered in `<head>`.
     *
     * @return list<string>
     */
    public function stylesheets(): array;

    /**
     * Ordered list of same-origin deferred script URLs rendered in `<head>`.
     *
     * @return list<string>
     */
    public function scripts(): array;

    /**
     * Optional default template variables exposed under `theme.variables`.
     *
     * @return array<string, mixed>
     */
    public function variables(): array;
}
