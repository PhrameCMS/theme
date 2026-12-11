<p>
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark-dark.svg">
    <source media="(prefers-color-scheme: light)" srcset="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark.svg">
    <img src="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark.svg" alt="PhrameCMS" width="40" height="40">
  </picture>
</p>

# PhrameCMS Theme (`phramecms/theme`)

Shared Theming & View Layer module for **PhrameCMS** (Wave 1).

## Installation

```bash
composer require phramecms/theme
```

## Responsibilities

- **Hexagonal Twig Anti-Corruption Layer**: Encapsulates `twig/twig` strictly inside `PhrameCms\Theme\Bridge\TwigTemplateRenderer` behind `TemplateRendererInterface`, `ThemeAwareTemplateRendererInterface`, `TemplateNamespaceProviderInterface`, and `TemplateFilterProviderInterface` — zero `Twig\*` types ever leak into public contracts.
- **Isolated `site` vs. `admin` Surfaces**: Provides generic `ThemeInterface` / `ThemeRegistry<T>`, `SiteThemeInterface` (`phrame.site_theme`), `AssetProviderInterface` / `AssetRegistry`, and scope-filtered `TemplateFilterDefinition` so public frontend themes and Admin UI share one model without colliding.
- **Hardened Static Asset Pipeline**: Serves Composer-packaged theme and extension assets at `/theme/assets/{file}` and `/theme/assets/ext/{namespace}/{file}` via stateless `StaticAssetResponder` with `realpath()` confinement, `X-Content-Type-Options: nosniff`, sandboxed `Content-Security-Policy` on `image/svg+xml` responses, and project overrides (`assets/site/`).
- **Turnkey `HtmlResponder` & `site.settings`**: Provides PSR-7 HTML/404/safe-redirect rendering with active theme metadata and optional `phramecms/config` `site.settings` persistence while staying 100% route-free on headless deployments.

## Quick Start

Register `ThemeModule` alongside `RoutingModule` in `Kernel`, then resolve `HtmlResponderInterface` (implemented by `HtmlResponder`) to render templates with active theme metadata and extension assets:

```php
<?php

declare(strict_types=1);

use PhrameCms\Core\Kernel;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\Theme\Contract\HtmlResponderInterface;
use PhrameCms\Theme\ThemeModule;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

$kernel = new Kernel([
    new RoutingModule(),
    new ThemeModule(
        siteTemplateOverridePaths: [__DIR__ . '/templates/site'],
        siteAssetsOverrideDir: __DIR__ . '/assets/site',
        cacheDir: __DIR__ . '/var/cache/twig',
        defaultSiteName: 'My Site',
    ),
]);
$kernel->boot();

/** @var HtmlResponderInterface $responder */
$responder = $kernel->container()->get(HtmlResponderInterface::class);

$handle = static fn(ServerRequestInterface $request): ResponseInterface => $responder->html(
    template: 'home.html.twig',
    context: ['title' => 'Welcome'],
    currentPath: $request->getUri()->getPath(),
);
```

Passing `currentPath: $request->getUri()->getPath()` enables path-scoped extension assets (such as providers restricted to `['/contact']`); omitting `currentPath` defaults asset matching to `'/'` (matching `pathPrefixes: []` and `['/']`). On headless deployments with no tagged `SiteThemeInterface` or `SiteAssetProviderInterface`, `ThemeRouteProvider` registers zero `/theme/assets/*` routes.

## Explicitly Out of Scope

- Interactive web form mapping, coercion, or field widgets (see [`phramecms/form`](https://github.com/PhrameCMS/form))
- Read-only field formatters or visual page builders
- Admin UI controllers, menus, or dashboards (see [`phramecms/admin`](https://github.com/PhrameCMS/admin))
- Node.js / npm / Vite asset pipelines or external CDNs

## Dependencies

- PHP `^8.5`
- `phramecms/core` (`^0.2`), `phramecms/routing` (`^0.2.1`)
- `psr/container` (`^2.0`), `psr/http-factory` (`^1.0`), `psr/http-message` (`^2.0`)
- `twig/twig` (`^3.30`, encapsulated strictly inside `PhrameCms\Theme\Bridge\*`)
- Optional (`suggest`): `phramecms/config` for `site.settings` persistence

## Local Verification

```bash
composer check
```

Runs PHP syntax linting (`composer lint`), PHPStan (`max`, `composer stan`), PHP-CS-Fixer (`--dry-run`, `composer cs:check`), and the PHPUnit test suite (`composer test`).

## Ecosystem

Part of the [PhrameCMS](https://github.com/PhrameCMS) multi-repo suite. See [`PhrameCMS/cms`](https://github.com/PhrameCMS/cms) for the starter distribution, RFC 003, and architecture docs.
