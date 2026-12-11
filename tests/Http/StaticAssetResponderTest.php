<?php

declare(strict_types=1);

namespace PhrameCms\Theme\Tests\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Theme\Asset\AssetRegistry;
use PhrameCms\Theme\Contract\AssetProviderInterface;
use PhrameCms\Theme\Contract\ThemeInterface;
use PhrameCms\Theme\Http\StaticAssetResponder;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class StaticAssetResponderTest extends TestCase
{
    private Psr17Factory $psr17;
    private StaticAssetResponder $responder;

    /** @var list<string> */
    private array $tempDirs = [];

    protected function setUp(): void
    {
        $this->psr17 = new Psr17Factory();
        $this->responder = new StaticAssetResponder($this->psr17, $this->psr17);
    }

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            self::removeDirectory($dir);
        }
        $this->tempDirs = [];
    }

    public function testServesActiveThemeAssetAndFallbackAssetsWithSecurityHeaders(): void
    {
        $themeDir = $this->createTempDir();
        $fallbackDir = $this->createTempDir();
        file_put_contents($themeDir . '/site.css', 'body { color: #111; }');
        file_put_contents($fallbackDir . '/site.css', 'body { color: #000; }');
        file_put_contents($fallbackDir . '/logo.svg', '<svg></svg>');

        $theme = self::makeTheme([
            'site.css' => ['path' => $themeDir . '/site.css', 'contentType' => 'text/css; charset=utf-8'],
        ]);
        $fallback = [
            'site.css' => ['path' => $fallbackDir . '/site.css', 'contentType' => 'text/css; charset=utf-8'],
            'logo.svg' => ['path' => $fallbackDir . '/logo.svg', 'contentType' => 'image/svg+xml'],
        ];

        // Active theme overrides fallback
        $response = $this->responder->serveThemeAsset(
            $this->makeRequest(['file' => 'site.css']),
            $theme,
            $fallback,
        );
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/css; charset=utf-8', $response->getHeaderLine('Content-Type'));
        self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        self::assertSame(StaticAssetResponder::ASSET_CACHE_CONTROL, $response->getHeaderLine('Cache-Control'));
        self::assertFalse($response->hasHeader('Content-Security-Policy'));
        self::assertSame('body { color: #111; }', (string) $response->getBody());

        // Fallback served when not in active theme
        $logoResponse = $this->responder->serveThemeAsset(
            $this->makeRequest(['file' => 'logo.svg']),
            $theme,
            $fallback,
        );
        self::assertSame(200, $logoResponse->getStatusCode());
        self::assertSame('image/svg+xml', $logoResponse->getHeaderLine('Content-Type'));
        self::assertSame('nosniff', $logoResponse->getHeaderLine('X-Content-Type-Options'));
        self::assertSame(
            "default-src 'none'; style-src 'unsafe-inline'; sandbox",
            $logoResponse->getHeaderLine('Content-Security-Policy'),
        );
        self::assertSame(
            StaticAssetResponder::SVG_CONTENT_SECURITY_POLICY,
            $logoResponse->getHeaderLine('Content-Security-Policy'),
        );
        self::assertSame('<svg></svg>', (string) $logoResponse->getBody());
    }

    public function testProjectOverrideDirectoryTakesPrecedenceAndEnforcesExtensionAllowlist(): void
    {
        $themeDir = $this->createTempDir();
        $overrideDir = $this->createTempDir();
        file_put_contents($themeDir . '/site.css', 'THEME_CSS');
        file_put_contents($overrideDir . '/site.css', 'OVERRIDE_CSS');
        file_put_contents($overrideDir . '/secret.php', '<?php echo "nope";');

        $theme = self::makeTheme([
            'site.css' => ['path' => $themeDir . '/site.css', 'contentType' => 'text/css; charset=utf-8'],
        ]);

        $cssResponse = $this->responder->serveThemeAsset(
            $this->makeRequest(['file' => 'site.css']),
            $theme,
            [],
            $overrideDir,
        );
        self::assertSame(200, $cssResponse->getStatusCode());
        self::assertSame('text/css; charset=utf-8', $cssResponse->getHeaderLine('Content-Type'));
        self::assertSame('OVERRIDE_CSS', (string) $cssResponse->getBody());

        // Disallowed override extension (.php) must NOT be served
        $phpResponse = $this->responder->serveThemeAsset(
            $this->makeRequest(['file' => 'secret.php']),
            $theme,
            [],
            $overrideDir,
        );
        self::assertSame(404, $phpResponse->getStatusCode());
        self::assertSame('nosniff', $phpResponse->getHeaderLine('X-Content-Type-Options'));
        self::assertSame(StaticAssetResponder::NOT_FOUND_CACHE_CONTROL, $phpResponse->getHeaderLine('Cache-Control'));
    }

    public function testRejectsTraversalAndSymlinkEscapeInOverrideThemeAndExtensionAssets(): void
    {
        $outsideDir = $this->createTempDir();
        $secretFile = $outsideDir . '/secret.css';
        file_put_contents($secretFile, 'SECRET');

        $overrideDir = $this->createTempDir();
        symlink($secretFile, $overrideDir . '/escaped.css');

        $themeDir = $this->createTempDir();
        symlink($secretFile, $themeDir . '/theme-escape.css');

        $extDir = $this->createTempDir();
        symlink($secretFile, $extDir . '/ext-escape.js');

        $theme = self::makeTheme([
            'theme-escape.css' => ['path' => $themeDir . '/theme-escape.css', 'contentType' => 'text/css'],
            'dotdot.css' => ['path' => $themeDir . '/../' . basename($outsideDir) . '/secret.css', 'contentType' => 'text/css'],
            'bad-ct.css' => ['path' => $secretFile, 'contentType' => "text/css\r\nEvil: 1"],
        ]);

        $registry = new AssetRegistry([
            self::makeProvider('widgets', [
                'ext-escape.js' => ['path' => $extDir . '/ext-escape.js', 'contentType' => 'application/javascript'],
            ]),
        ]);

        // Override symlink escape
        self::assertSame(
            404,
            $this->responder->serveThemeAsset($this->makeRequest(['file' => 'escaped.css']), null, [], $overrideDir)->getStatusCode(),
        );

        // Theme symlink escape
        self::assertSame(
            404,
            $this->responder->serveThemeAsset($this->makeRequest(['file' => 'theme-escape.css']), $theme)->getStatusCode(),
        );

        // Theme declared .. segment
        self::assertSame(
            404,
            $this->responder->serveThemeAsset($this->makeRequest(['file' => 'dotdot.css']), $theme)->getStatusCode(),
        );

        // Invalid contentType in theme asset
        self::assertSame(
            404,
            $this->responder->serveThemeAsset($this->makeRequest(['file' => 'bad-ct.css']), $theme)->getStatusCode(),
        );

        // Traversal asset keys
        foreach (['../secret.css', 'sub/file.css', 'noext', '', '..'] as $badKey) {
            $resp = $this->responder->serveThemeAsset($this->makeRequest(['file' => $badKey]), $theme, [], $overrideDir);
            self::assertSame(404, $resp->getStatusCode());
            self::assertSame('nosniff', $resp->getHeaderLine('X-Content-Type-Options'));
            self::assertSame('no-store', $resp->getHeaderLine('Cache-Control'));
        }

        // Extension symlink escape
        $extEscapeResp = $this->responder->serveExtensionAsset(
            $this->makeRequest(['namespace' => 'widgets', 'file' => 'ext-escape.js']),
            $registry,
        );
        self::assertSame(404, $extEscapeResp->getStatusCode());
        self::assertSame('nosniff', $extEscapeResp->getHeaderLine('X-Content-Type-Options'));
    }

    public function testServesValidExtensionAssetAndHandlesUnknownRequests(): void
    {
        $extDir = $this->createTempDir();
        file_put_contents($extDir . '/widget.js', 'console.log("ok");');

        $registry = new AssetRegistry([
            self::makeProvider('widgets', [
                'widget.js' => ['path' => $extDir . '/widget.js', 'contentType' => 'application/javascript; charset=utf-8'],
            ]),
        ]);

        $response = $this->responder->serveExtensionAsset(
            $this->makeRequest(['namespace' => 'widgets', 'file' => 'widget.js']),
            $registry,
        );
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/javascript; charset=utf-8', $response->getHeaderLine('Content-Type'));
        self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        self::assertSame(StaticAssetResponder::ASSET_CACHE_CONTROL, $response->getHeaderLine('Cache-Control'));
        self::assertSame('console.log("ok");', (string) $response->getBody());

        // Unknown namespace / unknown file / invalid namespace
        self::assertSame(
            404,
            $this->responder->serveExtensionAsset($this->makeRequest(['namespace' => 'unknown', 'file' => 'widget.js']), $registry)->getStatusCode(),
        );
        self::assertSame(
            404,
            $this->responder->serveExtensionAsset($this->makeRequest(['namespace' => 'Bad-NS', 'file' => 'widget.js']), $registry)->getStatusCode(),
        );
        self::assertSame(
            404,
            $this->responder->serveExtensionAsset($this->makeRequest(['namespace' => 'widgets', 'file' => 'missing.js']), $registry)->getStatusCode(),
        );
    }

    public function testEmitsSandboxedCspForSvgAssetsAndOmitsForNonSvgAssets(): void
    {
        $expectedCsp = "default-src 'none'; style-src 'unsafe-inline'; sandbox";
        self::assertSame($expectedCsp, StaticAssetResponder::SVG_CONTENT_SECURITY_POLICY);

        $themeDir = $this->createTempDir();
        $overrideDir = $this->createTempDir();
        $extDir = $this->createTempDir();

        file_put_contents($themeDir . '/icon.svg', '<svg id="theme"/>');
        file_put_contents($themeDir . '/icon-param.svg', '<svg id="param"/>');
        file_put_contents($themeDir . '/icon-upper.svg', '<svg id="upper"/>');
        file_put_contents($themeDir . '/site.css', 'body {}');
        file_put_contents($themeDir . '/app.js', 'console.log(1);');
        file_put_contents($themeDir . '/photo.png', "\x89PNG");
        file_put_contents($themeDir . '/custom.dat', 'data');
        file_put_contents($overrideDir . '/override.svg', '<svg id="override"/>');
        file_put_contents($overrideDir . '/override.png', "\x89PNG");
        file_put_contents($extDir . '/badge.svg', '<svg id="ext"/>');
        file_put_contents($extDir . '/badge-param.svg', '<svg id="ext-param"/>');
        file_put_contents($extDir . '/widget.js', 'console.log(2);');

        $theme = self::makeTheme([
            'icon.svg' => ['path' => $themeDir . '/icon.svg', 'contentType' => 'image/svg+xml'],
            'icon-param.svg' => ['path' => $themeDir . '/icon-param.svg', 'contentType' => 'image/svg+xml; charset=utf-8'],
            'icon-upper.svg' => ['path' => $themeDir . '/icon-upper.svg', 'contentType' => 'Image/SVG+XML ; charset=utf-8'],
            'site.css' => ['path' => $themeDir . '/site.css', 'contentType' => 'text/css; charset=utf-8'],
            'app.js' => ['path' => $themeDir . '/app.js', 'contentType' => 'application/javascript; charset=utf-8'],
            'photo.png' => ['path' => $themeDir . '/photo.png', 'contentType' => 'image/png'],
            'custom.dat' => ['path' => $themeDir . '/custom.dat', 'contentType' => 'text/plain; fallback=image/svg+xml'],
        ]);

        $registry = new AssetRegistry([
            self::makeProvider('widgets', [
                'badge.svg' => ['path' => $extDir . '/badge.svg', 'contentType' => 'image/svg+xml'],
                'badge-param.svg' => ['path' => $extDir . '/badge-param.svg', 'contentType' => 'IMAGE/SVG+XML; charset=utf-8'],
                'widget.js' => ['path' => $extDir . '/widget.js', 'contentType' => 'application/javascript; charset=utf-8'],
            ]),
        ]);

        // Theme SVG assets (exact, parameterized, mixed-case + whitespace before parameter)
        foreach (['icon.svg', 'icon-param.svg', 'icon-upper.svg'] as $svgKey) {
            $resp = $this->responder->serveThemeAsset($this->makeRequest(['file' => $svgKey]), $theme);
            self::assertSame(200, $resp->getStatusCode(), $svgKey);
            self::assertSame($expectedCsp, $resp->getHeaderLine('Content-Security-Policy'), $svgKey);
        }

        // Override SVG asset
        $overrideSvgResp = $this->responder->serveThemeAsset(
            $this->makeRequest(['file' => 'override.svg']),
            $theme,
            [],
            $overrideDir,
        );
        self::assertSame(200, $overrideSvgResp->getStatusCode());
        self::assertSame('image/svg+xml', $overrideSvgResp->getHeaderLine('Content-Type'));
        self::assertSame($expectedCsp, $overrideSvgResp->getHeaderLine('Content-Security-Policy'));

        // Extension SVG assets (exact and parameterized)
        foreach (['badge.svg', 'badge-param.svg'] as $extSvgKey) {
            $resp = $this->responder->serveExtensionAsset(
                $this->makeRequest(['namespace' => 'widgets', 'file' => $extSvgKey]),
                $registry,
            );
            self::assertSame(200, $resp->getStatusCode(), $extSvgKey);
            self::assertSame($expectedCsp, $resp->getHeaderLine('Content-Security-Policy'), $extSvgKey);
        }

        // Non-SVG theme assets MUST NOT emit Content-Security-Policy
        foreach (['site.css', 'app.js', 'photo.png', 'custom.dat'] as $nonSvgKey) {
            $resp = $this->responder->serveThemeAsset($this->makeRequest(['file' => $nonSvgKey]), $theme);
            self::assertSame(200, $resp->getStatusCode(), $nonSvgKey);
            self::assertFalse($resp->hasHeader('Content-Security-Policy'), $nonSvgKey);
        }

        // Non-SVG override and extension assets MUST NOT emit Content-Security-Policy
        $overridePngResp = $this->responder->serveThemeAsset(
            $this->makeRequest(['file' => 'override.png']),
            $theme,
            [],
            $overrideDir,
        );
        self::assertSame(200, $overridePngResp->getStatusCode());
        self::assertFalse($overridePngResp->hasHeader('Content-Security-Policy'));

        $extJsResp = $this->responder->serveExtensionAsset(
            $this->makeRequest(['namespace' => 'widgets', 'file' => 'widget.js']),
            $registry,
        );
        self::assertSame(200, $extJsResp->getStatusCode());
        self::assertFalse($extJsResp->hasHeader('Content-Security-Policy'));
    }

    /**
     * @param array<string, string> $params
     */
    private function makeRequest(array $params): ServerRequestInterface
    {
        return $this->psr17
            ->createServerRequest('GET', '/theme/assets')
            ->withAttribute(HttpKernel::ROUTE_PARAMS_ATTRIBUTE, $params);
    }

    /**
     * @param array<string, array{path: string, contentType: string}> $assets
     */
    private static function makeTheme(array $assets): ThemeInterface
    {
        return new readonly class ($assets) implements ThemeInterface {
            /**
             * @param array<string, array{path: string, contentType: string}> $assets
             */
            public function __construct(private array $assets) {}

            public function id(): string
            {
                return 'sample';
            }

            public function label(): string
            {
                return 'Sample';
            }

            public function templatePaths(): array
            {
                return [];
            }

            public function assets(): array
            {
                return $this->assets;
            }

            public function stylesheets(): array
            {
                return [];
            }

            public function scripts(): array
            {
                return [];
            }

            public function variables(): array
            {
                return [];
            }
        };
    }

    /**
     * @param array<string, array{path: string, contentType: string}> $assets
     */
    private static function makeProvider(string $namespace, array $assets): AssetProviderInterface
    {
        return new readonly class ($namespace, $assets) implements AssetProviderInterface {
            /**
             * @param array<string, array{path: string, contentType: string}> $assets
             */
            public function __construct(
                private string $namespace,
                private array $assets,
            ) {}

            public function namespace(): string
            {
                return $this->namespace;
            }

            public function assets(): array
            {
                return $this->assets;
            }

            public function stylesheets(): array
            {
                return [];
            }

            public function scripts(): array
            {
                return [];
            }

            public function pathPrefixes(): array
            {
                return [];
            }
        };
    }

    private function createTempDir(): string
    {
        $dir = sys_get_temp_dir() . '/phrame-theme-asset-' . bin2hex(random_bytes(6));
        mkdir($dir, 0o777, true);
        $this->tempDirs[] = $dir;

        return $dir;
    }

    private static function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $item) {
            if (!$item instanceof SplFileInfo) {
                continue;
            }

            $path = $item->getPathname();
            if ($item->isLink() || $item->isFile()) {
                unlink($path);
            } elseif ($item->isDir()) {
                rmdir($path);
            }
        }

        rmdir($dir);
    }
}
