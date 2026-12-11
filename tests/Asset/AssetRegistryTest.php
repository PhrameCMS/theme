<?php

declare(strict_types=1);

namespace PhrameCms\Theme\Tests\Asset;

use PhrameCms\Theme\Asset\AssetRegistry;
use PhrameCms\Theme\Contract\AssetProviderInterface;
use PhrameCms\Theme\Exception\ThemeException;
use PHPUnit\Framework\TestCase;

final class AssetRegistryTest extends TestCase
{
    public function testResolvesAllowlistedAssetsAndPathScopedUrls(): void
    {
        $globalProvider = self::makeProvider(
            namespace: 'common_ui',
            assets: [
                'common.css' => ['path' => '/tmp/common.css', 'contentType' => 'text/css; charset=utf-8'],
            ],
            stylesheets: ['/theme/assets/ext/common_ui/common.css'],
            scripts: ['/theme/assets/ext/common_ui/common.js'],
            pathPrefixes: [],
        );
        $blogProvider = self::makeProvider(
            namespace: 'blog_ui',
            assets: [
                'blog.js' => ['path' => '/tmp/blog.js', 'contentType' => 'application/javascript; charset=utf-8'],
            ],
            stylesheets: ['/theme/assets/ext/common_ui/common.css', '/theme/assets/ext/blog_ui/blog.css'],
            scripts: ['/theme/assets/ext/blog_ui/blog.js'],
            pathPrefixes: ['/blog/', '/articles'],
        );
        $rootProvider = self::makeProvider(
            namespace: 'root_ui',
            assets: [],
            stylesheets: ['/theme/assets/ext/root_ui/root.css'],
            scripts: [],
            pathPrefixes: ['/'],
        );

        $registry = new AssetRegistry([$globalProvider, $blogProvider, $rootProvider]);

        self::assertSame(['common_ui', 'blog_ui', 'root_ui'], $registry->namespaces());
        self::assertSame(
            ['path' => '/tmp/common.css', 'contentType' => 'text/css; charset=utf-8'],
            $registry->resolveAsset('common_ui', 'common.css'),
        );
        self::assertNull($registry->resolveAsset('common_ui', 'missing.css'));
        self::assertNull($registry->resolveAsset('BadNS', 'common.css'));
        self::assertNull($registry->resolveAsset('common_ui', '../evil.css'));

        // Matches /blog and /blog/post, deduplicating common.css
        self::assertSame(
            [
                '/theme/assets/ext/common_ui/common.css',
                '/theme/assets/ext/blog_ui/blog.css',
                '/theme/assets/ext/root_ui/root.css',
            ],
            $registry->stylesheetsForPath('/blog/my-post'),
        );
        self::assertSame(
            [
                '/theme/assets/ext/common_ui/common.js',
                '/theme/assets/ext/blog_ui/blog.js',
            ],
            $registry->scriptsForPath('/blog/'),
        );

        // Must NOT match /blogger (segment boundary)
        self::assertSame(
            [
                '/theme/assets/ext/common_ui/common.css',
                '/theme/assets/ext/root_ui/root.css',
            ],
            $registry->stylesheetsForPath('/blogger'),
        );
        self::assertSame(
            ['/theme/assets/ext/common_ui/common.js'],
            $registry->scriptsForPath('/blogger'),
        );

        // Non-leading-slash current path should not match '/' prefix
        self::assertSame(
            ['/theme/assets/ext/common_ui/common.css'],
            $registry->stylesheetsForPath('relative'),
        );
    }

    public function testRejectsInvalidNamespaceSyntax(): void
    {
        $this->expectException(ThemeException::class);
        $this->expectExceptionMessage('Invalid asset namespace "Bad-Ns"');

        new AssetRegistry([self::makeProvider('Bad-Ns')]);
    }

    public function testRejectsAllReservedNamespaces(): void
    {
        foreach (AssetRegistry::RESERVED_NAMESPACES as $reserved) {
            try {
                new AssetRegistry([self::makeProvider($reserved)]);
                self::fail(sprintf('Expected ThemeException for reserved namespace "%s".', $reserved));
            } catch (ThemeException $exception) {
                self::assertStringContainsString('is reserved', $exception->getMessage());
            }
        }
    }

    public function testRejectsDuplicateNamespace(): void
    {
        $this->expectException(ThemeException::class);
        $this->expectExceptionMessage('Duplicate asset namespace "widgets"');

        new AssetRegistry([self::makeProvider('widgets'), self::makeProvider('widgets')]);
    }

    public function testRejectsInvalidAssetKey(): void
    {
        $this->expectException(ThemeException::class);
        $this->expectExceptionMessage('Invalid asset key "../secret.css"');

        new AssetRegistry([
            self::makeProvider('widgets', assets: [
                '../secret.css' => ['path' => '/tmp/a.css', 'contentType' => 'text/css'],
            ]),
        ]);
    }

    public function testRejectsInvalidAssetPath(): void
    {
        $this->expectException(ThemeException::class);
        $this->expectExceptionMessage('Invalid file path for asset "widgets/a.css"');

        new AssetRegistry([
            self::makeProvider('widgets', assets: [
                'a.css' => ['path' => "   \n", 'contentType' => 'text/css'],
            ]),
        ]);
    }

    public function testRejectsInvalidAssetContentType(): void
    {
        $this->expectException(ThemeException::class);
        $this->expectExceptionMessage('Invalid Content-Type for asset "widgets/a.css"');

        new AssetRegistry([
            self::makeProvider('widgets', assets: [
                'a.css' => ['path' => '/tmp/a.css', 'contentType' => "text/css\r\nX-Evil: 1"],
            ]),
        ]);
    }

    public function testRejectsUnsafeStylesheetAndScriptUrls(): void
    {
        $this->expectException(ThemeException::class);
        $this->expectExceptionMessage('Invalid stylesheet URL "https://evil.example/a.css"');

        new AssetRegistry([
            self::makeProvider('widgets', stylesheets: ['https://evil.example/a.css']),
        ]);
    }

    public function testRejectsInvalidPathPrefix(): void
    {
        $this->expectException(ThemeException::class);
        $this->expectExceptionMessage('Invalid path prefix "//evil"');

        new AssetRegistry([
            self::makeProvider('widgets', pathPrefixes: ['//evil']),
        ]);
    }

    /**
     * @param array<string, array{path: string, contentType: string}> $assets
     * @param list<string> $stylesheets
     * @param list<string> $scripts
     * @param list<string> $pathPrefixes
     */
    private static function makeProvider(
        string $namespace,
        array $assets = [],
        array $stylesheets = [],
        array $scripts = [],
        array $pathPrefixes = [],
    ): AssetProviderInterface {
        return new readonly class ($namespace, $assets, $stylesheets, $scripts, $pathPrefixes) implements AssetProviderInterface {
            /**
             * @param array<string, array{path: string, contentType: string}> $assets
             * @param list<string> $stylesheets
             * @param list<string> $scripts
             * @param list<string> $pathPrefixes
             */
            public function __construct(
                private string $namespace,
                private array $assets,
                private array $stylesheets,
                private array $scripts,
                private array $pathPrefixes,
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
                return $this->stylesheets;
            }

            public function scripts(): array
            {
                return $this->scripts;
            }

            public function pathPrefixes(): array
            {
                return $this->pathPrefixes;
            }
        };
    }
}
