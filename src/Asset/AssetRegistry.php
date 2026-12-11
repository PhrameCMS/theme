<?php

declare(strict_types=1);

namespace PhrameCms\Theme\Asset;

use PhrameCms\Theme\Contract\AssetProviderInterface;
use PhrameCms\Theme\Exception\ThemeException;
use PhrameCms\Theme\Http\StaticAssetResponder;

/**
 * Validated registry of module/extension {@see AssetProviderInterface} services.
 *
 * Enforces strict namespace naming, duplicate namespace rejection, allowlist key
 * validation, same-origin CSP URL checks, and optional path-prefix scoping.
 */
final readonly class AssetRegistry
{
    public const string NAMESPACE_PATTERN = '/\A[a-z][a-z0-9_]*\z/';

    /** @var list<string> */
    public const array RESERVED_NAMESPACES = [
        'admin',
        'admin_base',
        'core',
        'default',
        'ext',
        'site',
        'site_base',
        'theme',
    ];

    /**
     * @var array<string, array{
     *     assets: array<string, array{path: string, contentType: string}>,
     *     stylesheets: list<string>,
     *     scripts: list<string>,
     *     pathPrefixes: list<string>,
     * }>
     */
    private array $providers;

    /**
     * @param iterable<AssetProviderInterface> $providers
     *
     * @throws ThemeException
     */
    public function __construct(iterable $providers = [])
    {
        $indexed = [];

        foreach ($providers as $provider) {
            $namespace = $provider->namespace();
            self::assertValidNamespace($namespace);

            if (array_key_exists($namespace, $indexed)) {
                throw new ThemeException(sprintf(
                    'Duplicate asset namespace "%s". Each AssetProviderInterface must declare a unique namespace.',
                    $namespace,
                ));
            }

            $validatedAssets = [];
            foreach ($provider->assets() as $key => $entry) {
                if (!StaticAssetResponder::isValidAssetKey($key)) {
                    throw new ThemeException(sprintf(
                        'Invalid asset key "%s" in asset namespace "%s".',
                        $key,
                        $namespace,
                    ));
                }

                $path = $entry['path'];
                if (trim($path) === '' || preg_match('/[\x00-\x1F\x7F]/', $path) === 1) {
                    throw new ThemeException(sprintf(
                        'Invalid file path for asset "%s/%s".',
                        $namespace,
                        $key,
                    ));
                }

                $contentType = trim($entry['contentType']);
                if ($contentType === '' || preg_match('/[\x00-\x1F\x7F]/', $contentType) === 1) {
                    throw new ThemeException(sprintf(
                        'Invalid Content-Type for asset "%s/%s".',
                        $namespace,
                        $key,
                    ));
                }

                $validatedAssets[$key] = [
                    'path' => $path,
                    'contentType' => $contentType,
                ];
            }

            $stylesheets = self::validateUrls($provider->stylesheets(), $namespace, 'stylesheet');
            $scripts = self::validateUrls($provider->scripts(), $namespace, 'script');
            $pathPrefixes = self::validatePathPrefixes($provider->pathPrefixes(), $namespace);

            $indexed[$namespace] = [
                'assets' => $validatedAssets,
                'stylesheets' => $stylesheets,
                'scripts' => $scripts,
                'pathPrefixes' => $pathPrefixes,
            ];
        }

        $this->providers = $indexed;
    }

    /**
     * Resolves an allowlisted asset entry by namespace and asset key, returning null
     * if either is invalid or unregistered.
     *
     * @return array{path: string, contentType: string}|null
     */
    public function resolveAsset(string $namespace, string $file): ?array
    {
        if (!self::isValidNamespaceSyntax($namespace) || !StaticAssetResponder::isValidAssetKey($file)) {
            return null;
        }

        return $this->providers[$namespace]['assets'][$file] ?? null;
    }

    /**
     * Returns ordered, deduplicated same-origin stylesheet URLs applicable to `$currentPath`.
     *
     * @return list<string>
     */
    public function stylesheetsForPath(string $currentPath): array
    {
        $urls = [];
        foreach ($this->providers as $entry) {
            if (!self::matchesPathPrefixes($currentPath, $entry['pathPrefixes'])) {
                continue;
            }

            foreach ($entry['stylesheets'] as $url) {
                if (!in_array($url, $urls, true)) {
                    $urls[] = $url;
                }
            }
        }

        return $urls;
    }

    /**
     * Returns ordered, deduplicated same-origin script URLs applicable to `$currentPath`.
     *
     * @return list<string>
     */
    public function scriptsForPath(string $currentPath): array
    {
        $urls = [];
        foreach ($this->providers as $entry) {
            if (!self::matchesPathPrefixes($currentPath, $entry['pathPrefixes'])) {
                continue;
            }

            foreach ($entry['scripts'] as $url) {
                if (!in_array($url, $urls, true)) {
                    $urls[] = $url;
                }
            }
        }

        return $urls;
    }

    /**
     * @return list<string>
     */
    public function namespaces(): array
    {
        return array_keys($this->providers);
    }

    public static function isValidNamespaceSyntax(string $namespace): bool
    {
        return preg_match(self::NAMESPACE_PATTERN, $namespace) === 1;
    }

    /**
     * @throws ThemeException
     */
    private static function assertValidNamespace(string $namespace): void
    {
        if (!self::isValidNamespaceSyntax($namespace)) {
            throw new ThemeException(sprintf(
                'Invalid asset namespace "%s". Namespaces must match ^[a-z][a-z0-9_]*$.',
                $namespace,
            ));
        }

        if (in_array($namespace, self::RESERVED_NAMESPACES, true)) {
            throw new ThemeException(sprintf(
                'Asset namespace "%s" is reserved and cannot be registered.',
                $namespace,
            ));
        }
    }

    /**
     * @param list<string> $urls
     *
     * @return list<string>
     *
     * @throws ThemeException
     */
    private static function validateUrls(array $urls, string $namespace, string $kind): array
    {
        $validated = [];
        foreach ($urls as $url) {
            if (preg_match('/\A\/(?![\/\\\\])[^\x00-\x1F\x7F]+\z/', $url) !== 1) {
                throw new ThemeException(sprintf(
                    'Invalid %s URL "%s" in asset namespace "%s". URLs must be same-origin relative paths starting with "/".',
                    $kind,
                    $url,
                    $namespace,
                ));
            }

            $validated[] = $url;
        }

        return $validated;
    }

    /**
     * @param list<string> $prefixes
     *
     * @return list<string>
     *
     * @throws ThemeException
     */
    private static function validatePathPrefixes(array $prefixes, string $namespace): array
    {
        $normalized = [];
        foreach ($prefixes as $prefix) {
            if (preg_match('/\A\/(?![\/\\\\])[^\x00-\x1F\x7F]*\z/', $prefix) !== 1) {
                throw new ThemeException(sprintf(
                    'Invalid path prefix "%s" in asset namespace "%s". Prefixes must start with "/".',
                    $prefix,
                    $namespace,
                ));
            }

            $trimmed = $prefix === '/' ? '/' : rtrim($prefix, '/');
            if (!in_array($trimmed, $normalized, true)) {
                $normalized[] = $trimmed;
            }
        }

        return $normalized;
    }

    /**
     * @param list<string> $prefixes
     */
    private static function matchesPathPrefixes(string $currentPath, array $prefixes): bool
    {
        if ($prefixes === []) {
            return true;
        }

        $normalizedCurrent = $currentPath === '/' ? '/' : rtrim($currentPath, '/');

        foreach ($prefixes as $prefix) {
            if ($prefix === '/') {
                if (str_starts_with($normalizedCurrent, '/')) {
                    return true;
                }
                continue;
            }

            if ($normalizedCurrent === $prefix || str_starts_with($normalizedCurrent, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }
}
