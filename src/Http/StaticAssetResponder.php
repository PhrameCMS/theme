<?php

declare(strict_types=1);

namespace PhrameCms\Theme\Http;

use PhrameCms\Routing\HttpKernel;
use PhrameCms\Theme\Asset\AssetRegistry;
use PhrameCms\Theme\Contract\ThemeInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Stateless, hardened static asset responder shared across site and admin surfaces.
 *
 * Enforces strict filename allowlisting, MIME allowlisting for project overrides,
 * `realpath()` directory confinement and symlink-escape rejection,
 * `X-Content-Type-Options: nosniff` on every response, and a sandboxed
 * `Content-Security-Policy` on `image/svg+xml` responses.
 */
final readonly class StaticAssetResponder
{
    public const string ASSET_KEY_PATTERN = '/^[a-zA-Z0-9][a-zA-Z0-9._-]*\.[a-zA-Z0-9]+$/D';
    public const string ASSET_CACHE_CONTROL = 'public, max-age=3600';
    public const string DEBUG_ASSET_CACHE_CONTROL = 'no-cache';
    public const string NOT_FOUND_CACHE_CONTROL = 'no-store';
    public const string SVG_CONTENT_SECURITY_POLICY = "default-src 'none'; style-src 'unsafe-inline'; sandbox";

    /** @var array<string, string> */
    public const array ALLOWED_OVERRIDE_EXTENSIONS = [
        'css' => 'text/css; charset=utf-8',
        'js' => 'application/javascript; charset=utf-8',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'ico' => 'image/x-icon',
        'woff2' => 'font/woff2',
        'woff' => 'font/woff',
    ];

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private StreamFactoryInterface $streamFactory,
        private bool $debug = false,
    ) {}

    /**
     * Serves an allowlisted theme asset (checking `$overrideDirectory` first, then
     * `$activeTheme->assets()`, then `$fallbackAssets`).
     *
     * @param array<string, array{path: string, contentType: string}> $fallbackAssets
     */
    public function serveThemeAsset(
        ServerRequestInterface $request,
        ?ThemeInterface $activeTheme,
        array $fallbackAssets = [],
        ?string $overrideDirectory = null,
    ): ResponseInterface {
        $params = $request->getAttribute(HttpKernel::ROUTE_PARAMS_ATTRIBUTE);
        $requestedFile = is_array($params) && is_string($params['file'] ?? null)
            ? $params['file']
            : '';

        if (!self::isValidAssetKey($requestedFile)) {
            return $this->notFound();
        }

        $overrideAsset = self::resolveOverrideAsset($requestedFile, $overrideDirectory);
        if ($overrideAsset !== null) {
            return $this->serveFile($overrideAsset['path'], $overrideAsset['contentType']);
        }

        $assets = self::mergeThemeAssets($fallbackAssets, $activeTheme);

        if (!array_key_exists($requestedFile, $assets)) {
            return $this->notFound();
        }

        $entry = $assets[$requestedFile];
        $contentType = trim($entry['contentType']);
        if ($contentType === '' || preg_match('/[\x00-\x1F\x7F]/', $contentType) === 1) {
            return $this->notFound();
        }

        $resolvedPath = self::resolveConfinedAssetPath($entry['path']);
        if ($resolvedPath === null) {
            return $this->notFound();
        }

        return $this->serveFile($resolvedPath, $contentType);
    }

    /**
     * Serves an extension asset allowlisted in `$assetRegistry` at `.../ext/{namespace}/{file}`.
     */
    public function serveExtensionAsset(
        ServerRequestInterface $request,
        AssetRegistry $assetRegistry,
    ): ResponseInterface {
        $params = $request->getAttribute(HttpKernel::ROUTE_PARAMS_ATTRIBUTE);
        $namespace = is_array($params) && is_string($params['namespace'] ?? null)
            ? $params['namespace']
            : '';
        $requestedFile = is_array($params) && is_string($params['file'] ?? null)
            ? $params['file']
            : '';

        if (!AssetRegistry::isValidNamespaceSyntax($namespace) || !self::isValidAssetKey($requestedFile)) {
            return $this->notFound();
        }

        $entry = $assetRegistry->resolveAsset($namespace, $requestedFile);
        if ($entry === null) {
            return $this->notFound();
        }

        $resolvedPath = self::resolveConfinedAssetPath($entry['path']);
        if ($resolvedPath === null) {
            return $this->notFound();
        }

        return $this->serveFile($resolvedPath, $entry['contentType']);
    }

    public static function isValidAssetKey(string $key): bool
    {
        if ($key === '' || str_contains($key, '..')) {
            return false;
        }

        return preg_match(self::ASSET_KEY_PATTERN, $key) === 1;
    }

    /**
     * @param array<string, array{path: string, contentType: string}> $fallbackAssets
     *
     * @return array<string, array{path: string, contentType: string}>
     */
    private static function mergeThemeAssets(array $fallbackAssets, ?ThemeInterface $activeTheme): array
    {
        $resolved = [];

        foreach ($fallbackAssets as $key => $entry) {
            if (self::isValidAssetKey($key)) {
                $resolved[$key] = $entry;
            }
        }

        if ($activeTheme !== null) {
            foreach ($activeTheme->assets() as $key => $entry) {
                if (self::isValidAssetKey($key)) {
                    $resolved[$key] = $entry;
                }
            }
        }

        return $resolved;
    }

    /**
     * @return array{path: string, contentType: string}|null
     */
    private static function resolveOverrideAsset(string $requestedFile, ?string $overrideDirectory): ?array
    {
        if ($overrideDirectory === null || trim($overrideDirectory) === '') {
            return null;
        }

        $extension = strtolower(pathinfo($requestedFile, PATHINFO_EXTENSION));
        if (!array_key_exists($extension, self::ALLOWED_OVERRIDE_EXTENSIONS)) {
            return null;
        }

        $baseOverrideDir = realpath($overrideDirectory);
        if ($baseOverrideDir === false) {
            return null;
        }

        $candidatePath = realpath($baseOverrideDir . DIRECTORY_SEPARATOR . $requestedFile);
        if (
            $candidatePath === false
            || !str_starts_with($candidatePath, $baseOverrideDir . DIRECTORY_SEPARATOR)
            || !is_file($candidatePath)
        ) {
            return null;
        }

        return [
            'path' => $candidatePath,
            'contentType' => self::ALLOWED_OVERRIDE_EXTENSIONS[$extension],
        ];
    }

    /**
     * Resolves an allowlisted asset path while rejecting `..` segments, ASCII control
     * characters, and symlinks that escape the file's declared parent directory.
     */
    private static function resolveConfinedAssetPath(string $declaredPath): ?string
    {
        if (
            trim($declaredPath) === ''
            || preg_match('/[\x00-\x1F\x7F]/', $declaredPath) === 1
            || preg_match('#(?:^|[\\/])\.\.(?:[\\/]|$)#', $declaredPath) === 1
        ) {
            return null;
        }

        $declaredDir = realpath(dirname($declaredPath));
        $resolvedPath = realpath($declaredPath);

        if (
            $declaredDir === false
            || $resolvedPath === false
            || !is_file($resolvedPath)
            || !str_starts_with($resolvedPath, $declaredDir . DIRECTORY_SEPARATOR)
        ) {
            return null;
        }

        return $resolvedPath;
    }

    private function serveFile(string $resolvedPath, string $contentType): ResponseInterface
    {
        $contents = file_get_contents($resolvedPath);

        if ($contents === false) {
            return $this->notFound();
        }

        $cacheControl = $this->debug ? self::DEBUG_ASSET_CACHE_CONTROL : self::ASSET_CACHE_CONTROL;

        $response = $this->responseFactory
            ->createResponse(200)
            ->withHeader('Content-Type', $contentType)
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Cache-Control', $cacheControl);

        if (self::isSvgContentType($contentType)) {
            $response = $response->withHeader('Content-Security-Policy', self::SVG_CONTENT_SECURITY_POLICY);
        }

        return $response->withBody($this->streamFactory->createStream($contents));
    }

    private static function isSvgContentType(string $contentType): bool
    {
        $essence = explode(';', $contentType)[0];

        return strtolower(trim($essence)) === 'image/svg+xml';
    }

    private function notFound(): ResponseInterface
    {
        return $this->responseFactory
            ->createResponse(404)
            ->withHeader('Content-Type', 'text/plain; charset=utf-8')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Cache-Control', self::NOT_FOUND_CACHE_CONTROL)
            ->withBody($this->streamFactory->createStream('Asset not found.'));
    }
}
