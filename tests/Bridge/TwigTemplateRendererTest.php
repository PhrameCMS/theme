<?php

declare(strict_types=1);

namespace PhrameCms\Theme\Tests\Bridge;

use PhrameCms\Theme\Bridge\TwigTemplateRenderer;
use PhrameCms\Theme\Contract\TemplateFilterDefinition;
use PhrameCms\Theme\Contract\TemplateFilterProviderInterface;
use PhrameCms\Theme\Contract\TemplateNamespaceProviderInterface;
use PhrameCms\Theme\Exception\TemplateException;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class TwigTemplateRendererTest extends TestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            self::removeDirectory($dir);
        }
        $this->tempDirs = [];
    }

    public function testHtmlAutoescapingAndStrictVariablesAreEnforced(): void
    {
        $dir = $this->createTempDir();
        file_put_contents($dir . '/hello.html.twig', '<p>{{ name }}</p>');

        $renderer = new TwigTemplateRenderer(templatePaths: $dir);
        self::assertSame(TwigTemplateRenderer::DEFAULT_SCOPE, $renderer->scope());

        $html = $renderer->render('hello.html.twig', ['name' => '<script>alert(1)</script>']);
        self::assertSame('<p>&lt;script&gt;alert(1)&lt;/script&gt;</p>', $html);

        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage('Failed to render template "hello.html.twig"');
        $renderer->render('hello.html.twig', []);
    }

    public function testLayeredOverridePrecedenceAndBaseNamespace(): void
    {
        $baseDir = $this->createTempDir();
        $themeDir = $this->createTempDir();
        $overrideDir = $this->createTempDir();

        file_put_contents($baseDir . '/layout.html.twig', 'BASE:{% block body %}base{% endblock %}');
        file_put_contents($baseDir . '/page.html.twig', 'BASE_PAGE');
        file_put_contents($themeDir . '/page.html.twig', '{% extends "@site_base/layout.html.twig" %}{% block body %}THEME{% endblock %}');
        file_put_contents($overrideDir . '/override.html.twig', 'OVERRIDE');

        $renderer = TwigTemplateRenderer::fromLayers(
            projectOverridePaths: [$overrideDir],
            activeThemePaths: [$themeDir],
            baseTemplatesDir: $baseDir,
            baseNamespace: 'site_base',
            scope: 'site',
        );

        self::assertSame('BASE:THEME', $renderer->render('page.html.twig'));
        self::assertSame('OVERRIDE', $renderer->render('override.html.twig'));

        // Adding override for page.html.twig takes precedence over theme
        file_put_contents($overrideDir . '/page.html.twig', 'PROJECT_PAGE');
        $renderer2 = TwigTemplateRenderer::fromLayers(
            projectOverridePaths: [$overrideDir],
            activeThemePaths: [$themeDir],
            baseTemplatesDir: $baseDir,
            baseNamespace: 'site_base',
        );
        self::assertSame('PROJECT_PAGE', $renderer2->render('page.html.twig'));
    }

    public function testEmptyMainNamespaceSupportsModuleNamespacedTemplates(): void
    {
        $moduleDir = $this->createTempDir();
        $overrideDir = $this->createTempDir();
        mkdir($overrideDir . '/modules/contact', 0o777, true);

        file_put_contents($moduleDir . '/form.html.twig', 'MODULE_FORM');
        file_put_contents($moduleDir . '/thanks.html.twig', 'MODULE_THANKS');
        file_put_contents($overrideDir . '/modules/contact/form.html.twig', 'OVERRIDDEN_FORM');

        $provider = new readonly class ($moduleDir) implements TemplateNamespaceProviderInterface {
            public function __construct(private string $dir) {}

            public function namespaces(): array
            {
                return ['contact' => $this->dir];
            }
        };

        $renderer = new TwigTemplateRenderer(
            baseTemplatesDir: null,
            baseNamespace: null,
            namespaceProviders: [$provider],
            projectOverridePaths: [$overrideDir],
        );

        self::assertSame('OVERRIDDEN_FORM', $renderer->render('@contact/form.html.twig'));
        self::assertSame('MODULE_THANKS', $renderer->render('@contact/thanks.html.twig'));
    }

    public function testDynamicThemeResolverAndRenderWithThemePathsSwitchImmediately(): void
    {
        $themeA = $this->createTempDir();
        $themeB = $this->createTempDir();
        file_put_contents($themeA . '/home.html.twig', 'THEME_A');
        file_put_contents($themeB . '/home.html.twig', 'THEME_B');

        $activePaths = [$themeA];
        $renderer = new TwigTemplateRenderer(
            activeThemePathsResolver: static function () use (&$activePaths): array {
                return $activePaths;
            },
        );

        self::assertSame('THEME_A', $renderer->render('home.html.twig'));

        // Switch active theme at runtime
        $activePaths = [$themeB];
        self::assertSame('THEME_B', $renderer->render('home.html.twig'));

        // Explicit renderWithThemePaths overrides resolver
        self::assertSame('THEME_A', $renderer->renderWithThemePaths('home.html.twig', [], [$themeA]));
    }

    public function testScopedFiltersAndSafeHtmlFlags(): void
    {
        $dir = $this->createTempDir();
        file_put_contents($dir . '/site.html.twig', '{{ val|all_upper }}|{{ val|site_tag }}|{{ val|site_safe }}');
        file_put_contents($dir . '/admin_only.html.twig', '{{ val|admin_only }}');

        $provider = new class implements TemplateFilterProviderInterface {
            public function filters(): array
            {
                return [
                    new TemplateFilterDefinition(
                        name: 'all_upper',
                        callable: static fn(string $v): string => strtoupper($v),
                    ),
                    new TemplateFilterDefinition(
                        name: 'site_tag',
                        callable: static fn(string $v): string => '<b>' . $v . '</b>',
                        isSafeHtml: false,
                        scopes: ['site'],
                    ),
                    new TemplateFilterDefinition(
                        name: 'site_safe',
                        callable: static fn(string $v): string => '<em>' . htmlspecialchars($v, ENT_QUOTES) . '</em>',
                        isSafeHtml: true,
                        scopes: ['site'],
                    ),
                    new TemplateFilterDefinition(
                        name: 'admin_only',
                        callable: static fn(string $v): string => 'ADMIN:' . $v,
                        scopes: ['admin'],
                    ),
                ];
            }
        };

        $siteRenderer = new TwigTemplateRenderer(
            templatePaths: $dir,
            scope: 'site',
            filterProviders: [$provider],
        );

        self::assertSame(
            'HI|&lt;b&gt;hi&lt;/b&gt;|<em>hi</em>',
            $siteRenderer->render('site.html.twig', ['val' => 'hi']),
        );

        $adminRenderer = new TwigTemplateRenderer(
            templatePaths: $dir,
            scope: 'admin',
            filterProviders: [$provider],
        );
        self::assertSame('ADMIN:ok', $adminRenderer->render('admin_only.html.twig', ['val' => 'ok']));

        // admin_only filter must NOT exist in site scope
        $this->expectException(TemplateException::class);
        $siteRenderer->render('admin_only.html.twig', ['val' => 'nope']);
    }

    public function testSameFilterNameAllowedAcrossDisjointScopesButRejectedInSameScope(): void
    {
        $dir = $this->createTempDir();
        file_put_contents($dir . '/t.html.twig', '{{ "x"|fmt }}');

        $siteFilter = new TemplateFilterDefinition('fmt', static fn(string $v): string => 'S:' . $v, scopes: ['site']);
        $adminFilter = new TemplateFilterDefinition('fmt', static fn(string $v): string => 'A:' . $v, scopes: ['admin']);

        $siteRenderer = new TwigTemplateRenderer(templatePaths: $dir, scope: 'site', filters: [$siteFilter, $adminFilter]);
        $adminRenderer = new TwigTemplateRenderer(templatePaths: $dir, scope: 'admin', filters: [$siteFilter, $adminFilter]);

        self::assertSame('S:x', $siteRenderer->render('t.html.twig'));
        self::assertSame('A:x', $adminRenderer->render('t.html.twig'));

        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage('Duplicate template filter "fmt" in scope "site".');
        new TwigTemplateRenderer(templatePaths: $dir, scope: 'site', filters: [$siteFilter, $siteFilter]);
    }

    public function testCacheDirectoryCompilesTemplates(): void
    {
        $dir = $this->createTempDir();
        $cacheDir = $this->createTempDir();
        file_put_contents($dir . '/cached.html.twig', 'Cached {{ v }}');

        $renderer = new TwigTemplateRenderer(templatePaths: $dir, cacheDir: $cacheDir, debug: false);
        self::assertSame('Cached 1', $renderer->render('cached.html.twig', ['v' => 1]));

        $cacheFiles = glob($cacheDir . '/*');
        self::assertIsArray($cacheFiles);
        self::assertNotEmpty($cacheFiles);
    }

    public function testRejectsEmptyTemplateName(): void
    {
        $renderer = new TwigTemplateRenderer();

        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage('Template name must be a non-empty string.');

        $renderer->render('   ');
    }

    public function testRejectsInvalidScope(): void
    {
        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage('Invalid renderer scope "Bad-Scope"');

        new TwigTemplateRenderer(scope: 'Bad-Scope');
    }

    public function testRejectsEmptyBaseTemplatesDir(): void
    {
        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage('Base template directory must be a non-empty string or null.');

        new TwigTemplateRenderer(baseTemplatesDir: '   ');
    }

    public function testRejectsBaseNamespaceWithoutBaseDir(): void
    {
        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage('Base template namespace "site_base" requires a non-null base template directory.');

        new TwigTemplateRenderer(baseTemplatesDir: null, baseNamespace: 'site_base');
    }

    public function testRejectsInvalidBaseNamespaceSyntax(): void
    {
        $dir = $this->createTempDir();

        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage('Invalid base template namespace "Bad-Ns"');

        new TwigTemplateRenderer(baseTemplatesDir: $dir, baseNamespace: 'Bad-Ns');
    }

    public function testRejectsReservedAndDuplicateNamespaces(): void
    {
        $dir = $this->createTempDir();

        try {
            new TwigTemplateRenderer(
                baseTemplatesDir: $dir,
                baseNamespace: 'admin_base',
                namespaces: ['admin_base' => $dir],
            );
            self::fail('Expected reserved base namespace to throw.');
        } catch (TemplateException $exception) {
            self::assertStringContainsString('Template namespace "admin_base" is reserved.', $exception->getMessage());
        }

        $provider = new readonly class ($dir) implements TemplateNamespaceProviderInterface {
            public function __construct(private string $dir) {}

            public function namespaces(): array
            {
                return ['blog' => $this->dir];
            }
        };

        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage('Duplicate template namespace "blog".');

        new TwigTemplateRenderer(namespaces: ['blog' => $dir], namespaceProviders: [$provider]);
    }

    public function testRejectsEmptyCacheDirAndInvalidNamespaceDir(): void
    {
        try {
            new TwigTemplateRenderer(cacheDir: '  ');
            self::fail('Expected empty cacheDir to throw.');
        } catch (TemplateException $exception) {
            self::assertStringContainsString('Template cache directory', $exception->getMessage());
        }

        try {
            new TwigTemplateRenderer(namespaces: ['Bad-Ns' => '/tmp']);
            self::fail('Expected invalid namespace name to throw.');
        } catch (TemplateException $exception) {
            self::assertStringContainsString('Invalid template namespace', $exception->getMessage());
        }

        try {
            new TwigTemplateRenderer(namespaces: ['blog' => '   ']);
            self::fail('Expected empty namespace dir to throw.');
        } catch (TemplateException $exception) {
            self::assertStringContainsString('must be a non-empty string', $exception->getMessage());
        }

        try {
            new TwigTemplateRenderer(namespaces: ['blog' => '/nonexistent/path/for/phrame/theme']);
            self::fail('Expected missing namespace dir to throw.');
        } catch (TemplateException $exception) {
            self::assertStringContainsString('must be an existing directory', $exception->getMessage());
        }

        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage('Template directory path must be a non-empty string.');
        new TwigTemplateRenderer(templatePaths: ['   ']);
    }

    private function createTempDir(): string
    {
        $dir = sys_get_temp_dir() . '/phrame-theme-twig-' . bin2hex(random_bytes(6));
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
