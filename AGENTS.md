# AGENTS.md — `phramecms/theme`

> Shared ecosystem rules: [`PhrameCMS/cms/docs/agentic-workflow.md`](https://github.com/PhrameCMS/cms/blob/main/docs/agentic-workflow.md)

## Module Purpose
`phramecms/theme` is the Wave-1 Shared Theming & View Layer for PhrameCMS:
- Hexagonal Twig rendering Anti-Corruption Layer (`TemplateRendererInterface`, `ThemeAwareTemplateRendererInterface`, `Bridge\TwigTemplateRenderer`)
- Unified theme and asset registries (`ThemeInterface`, `SiteThemeInterface`, `ThemeRegistry<T>`, `AssetProviderInterface`, `SiteAssetProviderInterface`, `AssetRegistry`)
- Scoped template filters (`TemplateFilterDefinition`, `TemplateFilterProviderInterface`)
- Stateless hardened static asset serving (`StaticAssetResponder`, `ThemeRouteProvider`)
- Optional `site.settings` configuration (`SiteSettings`, `SiteSettingsSchemaProvider`, `SiteSettingsResolver`) and turnkey `HtmlResponderInterface` / `HtmlResponder`

## Zero Vendor Leak Boundary (Twig)
- `twig/twig` (`^3.30`) is strictly an internal rendering engine inside `PhrameCms\Theme\Bridge\*`.
- `Twig\*` types MUST NEVER appear in `PhrameCms\Theme\Contract\*` or any class outside `PhrameCms\Theme\Bridge\*`.
- `TwigTemplateRenderer` MUST ALWAYS enforce `'autoescape' => 'html'` and `'strict_variables' => true`.

## Security & Isolation Invariants (Non-Negotiable)
- **Named site services only**: `ThemeModule` registers `SITE_THEME_REGISTRY_SERVICE`, `SITE_ASSET_REGISTRY_SERVICE`, and `SITE_RENDERER_SERVICE` under named service IDs (never bare `ThemeRegistry::class` or `AssetRegistry::class`) so `site` and `admin` surfaces never collide.
- **Headless safety**: `ThemeRouteProvider` MUST register zero HTTP routes when no `SiteThemeInterface` or `SiteAssetProviderInterface` is registered.
- **Asset confinement**: `StaticAssetResponder` MUST enforce `ASSET_KEY_PATTERN`, `ALLOWED_OVERRIDE_EXTENSIONS`, `realpath()` confinement on override/theme/extension directories, and `X-Content-Type-Options: nosniff` on every asset response.
- **Same-origin URLs & Open Redirect protection**: Both `ThemeRegistry` and `AssetRegistry` validate `stylesheets()`/`scripts()` strictly as same-origin relative `/` paths. `HtmlResponder::redirect()` validates targets via `SafeUrlValidator::isSafeRelativePath()` by default and only permits `http(s)://` URLs via `SafeUrlValidator::isSafeUrl()` when `$allowExternal === true`.

## Strict Boundaries (Non-Goals)
- No interactive web form engine or field widgets (`phramecms/form`)
- No Admin UI controllers, menus, or Admin-specific themes (`phramecms/admin`)
- No dependencies on `phramecms/database`, `phramecms/user`, `phramecms/entity`, `phramecms/proposal`, `phramecms/api`, `phramecms/mcp`, `phramecms/cli`, or `phramecms/admin` (`phramecms/config` is strictly optional via `interface_exists()`)
- No Node.js / npm pipelines or external CDN assets

## Coding Standards
- PHP `^8.5`, `declare(strict_types=1);` in every PHP file.
- PSR-4 namespace: `PhrameCms\Theme\` -> `src/`, tests: `PhrameCms\Theme\Tests\` -> `tests/`.
- All tests MUST run in-process with zero external DB servers or live web servers.

## Workflow & Verification
1. Pick issues with `status/ready` + zero open GitHub issue blockers.
2. Flip to `status/in-progress`, branch `feat/issue-<id>-<slug>`, implement + tests.
3. Run `composer check` before pushing.
4. Open PR with `Closes #<id>`, flip issue to `status/in-review`. Human merge by default unless `agent/auto-merge` is set and CI is green.
