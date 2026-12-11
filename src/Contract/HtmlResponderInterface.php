<?php

declare(strict_types=1);

namespace PhrameCms\Theme\Contract;

use PhrameCms\Theme\Exception\TemplateException;
use PhrameCms\Theme\Exception\ThemeException;
use Psr\Http\Message\ResponseInterface;

interface HtmlResponderInterface
{
    /**
     * Renders a template into an HTML PSR-7 response with active theme presentation context.
     *
     * When `$currentPath` is `null`, extension asset matching defaults to `'/'`, matching
     * providers with `pathPrefixes: []` or `pathPrefixes: ['/']` while excluding more
     * specific path-scoped prefixes (such as `['/contact']`).
     *
     * @param array<string, mixed> $context
     *
     * @throws TemplateException
     */
    public function html(
        string $template,
        array $context = [],
        int $status = 200,
        ?string $currentPath = null,
    ): ResponseInterface;

    /**
     * Renders a 404 Not Found HTML PSR-7 response.
     *
     * When `$currentPath` is `null`, extension asset matching defaults to `'/'` (same as
     * {@see self::html()}).
     *
     * @param array<string, mixed> $context
     *
     * @throws TemplateException
     */
    public function notFound(
        string $template,
        array $context = [],
        ?string $currentPath = null,
    ): ResponseInterface;

    /**
     * Builds a validated HTTP redirect response.
     *
     * Enforces same-origin relative `/` paths by default; set `$allowExternal: true`
     * to also permit validated `http://` / `https://` URLs.
     *
     * @throws ThemeException
     */
    public function redirect(
        string $location,
        int $status = 302,
        bool $allowExternal = false,
    ): ResponseInterface;
}
