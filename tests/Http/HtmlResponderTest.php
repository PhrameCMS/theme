<?php

declare(strict_types=1);

namespace PhrameCms\Theme\Tests\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use PhrameCms\Theme\Asset\AssetRegistry;
use PhrameCms\Theme\Bridge\TwigTemplateRenderer;
use PhrameCms\Theme\Config\SiteSettingsResolver;
use PhrameCms\Theme\Contract\AssetProviderInterface;
use PhrameCms\Theme\Contract\SiteThemeInterface;
use PhrameCms\Theme\Contract\TemplateRendererInterface;
use PhrameCms\Theme\Contract\ThemeAwareTemplateRendererInterface;
use PhrameCms\Theme\Exception\ThemeException;
use PhrameCms\Theme\Http\HtmlResponder;
use PhrameCms\Theme\ThemeRegistry;
use PHPUnit\Framework\TestCase;

final class HtmlResponderTest extends TestCase
{
    private Psr17Factory $psr17;

    protected function setUp(): void
    {
        $this->psr17 = new Psr17Factory();
    }

    public function testHtmlInjectsThemeMetadataAndMergesPathScopedAssets(): void
    {
        $theme = new class implements SiteThemeInterface {
            public function id(): string
            {
                return 'canine';
            }

            public function label(): string
            {
                return 'Canine Compass';
            }

            public function templatePaths(): array
            {
                return ['/themes/canine/templates'];
            }

            public function assets(): array
            {
                return [];
            }

            public function stylesheets(): array
            {
                return ['/theme/assets/site.css'];
            }

            public function scripts(): array
            {
                return ['/theme/assets/site.js'];
            }

            public function variables(): array
            {
                return ['accent' => 'amber'];
            }
        };

        $provider = new class implements AssetProviderInterface {
            public function namespace(): string
            {
                return 'forms';
            }

            public function assets(): array
            {
                return [];
            }

            public function stylesheets(): array
            {
                return ['/theme/assets/site.css', '/theme/assets/ext/forms/form.css'];
            }

            public function scripts(): array
            {
                return ['/theme/assets/site.js', '/theme/assets/ext/forms/form.js'];
            }

            public function pathPrefixes(): array
            {
                return ['/contact'];
            }
        };

        $captured = [];
        $renderer = new class ($captured) implements ThemeAwareTemplateRendererInterface {
            /** @param array<string, mixed> $captured */
            public function __construct(public array &$captured) {}

            public function render(string $template, array $context = []): string
            {
                $this->captured = ['method' => 'render', 'template' => $template, 'context' => $context];

                return '<plain/>';
            }

            public function renderWithThemePaths(string $template, array $context = [], array $activeThemePaths = []): string
            {
                $this->captured = [
                    'method' => 'renderWithThemePaths',
                    'template' => $template,
                    'context' => $context,
                    'paths' => $activeThemePaths,
                ];

                return '<h1>Rendered</h1>';
            }
        };

        $resolver = new SiteSettingsResolver(
            themeRegistry: new ThemeRegistry([$theme]),
            defaultSiteName: 'My Dog Site',
        );
        $assetRegistry = new AssetRegistry([$provider]);

        $responder = new HtmlResponder(
            renderer: $renderer,
            responseFactory: $this->psr17,
            streamFactory: $this->psr17,
            settingsResolver: $resolver,
            assetRegistry: $assetRegistry,
        );

        $response = $responder->html('contact.html.twig', ['title' => 'Contact'], status: 201, currentPath: '/contact');
        self::assertSame(201, $response->getStatusCode());
        self::assertSame('text/html; charset=utf-8', $response->getHeaderLine('Content-Type'));
        self::assertSame('<h1>Rendered</h1>', (string) $response->getBody());
        self::assertSame('renderWithThemePaths', $captured['method']);
        self::assertSame(['/themes/canine/templates'], $captured['paths']);

        /** @var array<string, mixed> $context */
        $context = $captured['context'];
        self::assertSame('Contact', $context['title']);
        self::assertSame('/contact', $context['current_path']);
        self::assertSame([
            'id' => 'canine',
            'label' => 'Canine Compass',
            'site_name' => 'My Dog Site',
            'stylesheets' => ['/theme/assets/site.css', '/theme/assets/ext/forms/form.css'],
            'scripts' => ['/theme/assets/site.js', '/theme/assets/ext/forms/form.js'],
            'variables' => ['accent' => 'amber'],
        ], $context['theme']);

        // Non-matching path omits form assets and propagates current_path
        $notFound = $responder->notFound('404.html.twig', currentPath: '/missing');
        self::assertSame(404, $notFound->getStatusCode());
        /** @var array<string, mixed> $nfContext */
        $nfContext = $captured['context'];
        self::assertSame('/missing', $nfContext['current_path']);
        /** @var array<string, mixed> $nfTheme */
        $nfTheme = $nfContext['theme'];
        self::assertSame(['/theme/assets/site.css'], $nfTheme['stylesheets']);
        self::assertSame(['/theme/assets/site.js'], $nfTheme['scripts']);
    }

    public function testHtmlIncludesUnrestrictedAndRootScopedAssetsWhenCurrentPathIsNull(): void
    {
        $globalProvider = new class implements AssetProviderInterface {
            public function namespace(): string
            {
                return 'global_ui';
            }

            public function assets(): array
            {
                return [];
            }

            public function stylesheets(): array
            {
                return ['/theme/assets/ext/global_ui/base.css'];
            }

            public function scripts(): array
            {
                return ['/theme/assets/ext/global_ui/base.js'];
            }

            public function pathPrefixes(): array
            {
                return [];
            }
        };

        $rootProvider = new class implements AssetProviderInterface {
            public function namespace(): string
            {
                return 'forms';
            }

            public function assets(): array
            {
                return [];
            }

            public function stylesheets(): array
            {
                return ['/theme/assets/ext/forms/form.css'];
            }

            public function scripts(): array
            {
                return ['/theme/assets/ext/forms/form.js'];
            }

            public function pathPrefixes(): array
            {
                return ['/'];
            }
        };

        $scopedProvider = new class implements AssetProviderInterface {
            public function namespace(): string
            {
                return 'contact_ui';
            }

            public function assets(): array
            {
                return [];
            }

            public function stylesheets(): array
            {
                return ['/theme/assets/ext/contact_ui/contact.css'];
            }

            public function scripts(): array
            {
                return ['/theme/assets/ext/contact_ui/contact.js'];
            }

            public function pathPrefixes(): array
            {
                return ['/contact'];
            }
        };

        $capturedContext = [];
        $renderer = new class ($capturedContext) implements TemplateRendererInterface {
            /** @param array<string, mixed> $capturedContext */
            public function __construct(public array &$capturedContext) {}

            public function render(string $template, array $context = []): string
            {
                $this->capturedContext = $context;

                return '<ok/>';
            }
        };

        $responder = new HtmlResponder(
            renderer: $renderer,
            responseFactory: $this->psr17,
            streamFactory: $this->psr17,
            assetRegistry: new AssetRegistry([$globalProvider, $rootProvider, $scopedProvider]),
        );

        $responder->html('home.html.twig');
        self::assertSame('/', $capturedContext['current_path']);

        /** @var array<string, mixed> $themeContext */
        $themeContext = $capturedContext['theme'];
        self::assertSame(
            ['/theme/assets/ext/global_ui/base.css', '/theme/assets/ext/forms/form.css'],
            $themeContext['stylesheets'],
        );
        self::assertSame(
            ['/theme/assets/ext/global_ui/base.js', '/theme/assets/ext/forms/form.js'],
            $themeContext['scripts'],
        );

        // notFound() with $currentPath = null also defaults to '/'
        $notFound = $responder->notFound('404.html.twig');
        self::assertSame(404, $notFound->getStatusCode());
        self::assertSame('/', $capturedContext['current_path']);

        /** @var array<string, mixed> $notFoundTheme */
        $notFoundTheme = $capturedContext['theme'];
        self::assertSame(
            ['/theme/assets/ext/global_ui/base.css', '/theme/assets/ext/forms/form.css'],
            $notFoundTheme['stylesheets'],
        );
        self::assertSame(
            ['/theme/assets/ext/global_ui/base.js', '/theme/assets/ext/forms/form.js'],
            $notFoundTheme['scripts'],
        );
    }

    public function testHtmlFallsBackToPlainTemplateRendererWithoutTheme(): void
    {
        $capturedContext = [];
        $renderer = new class ($capturedContext) implements TemplateRendererInterface {
            /** @param array<string, mixed> $capturedContext */
            public function __construct(public array &$capturedContext) {}

            public function render(string $template, array $context = []): string
            {
                $this->capturedContext = $context;

                return '<p>ok</p>';
            }
        };

        $responder = new HtmlResponder(
            renderer: $renderer,
            responseFactory: $this->psr17,
            streamFactory: $this->psr17,
            defaultSiteName: '   ',
        );

        $response = $responder->html('@mod/page.html.twig');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('<p>ok</p>', (string) $response->getBody());
        self::assertSame([
            'id' => null,
            'label' => null,
            'site_name' => 'PhrameCMS',
            'stylesheets' => [],
            'scripts' => [],
            'variables' => [],
        ], $capturedContext['theme']);
    }

    public function testRedirectEnforcesSafeRelativePathByDefaultAndAllowsExternalWhenOptedIn(): void
    {
        $renderer = new class implements TemplateRendererInterface {
            public function render(string $template, array $context = []): string
            {
                return '';
            }
        };

        $responder = new HtmlResponder($renderer, $this->psr17, $this->psr17);

        $relative = $responder->redirect('/contact?sent=1', status: 303);
        self::assertSame(303, $relative->getStatusCode());
        self::assertSame('/contact?sent=1', $relative->getHeaderLine('Location'));

        $blockedByDefault = [
            'https://evil.example/phish',
            'http://evil.example/phish',
            '//evil.example/phish',
            '/\\evil.example/phish',
            'javascript:alert(1)',
            'data:text/html,hi',
            "/ok\r\nSet-Cookie: bad=1",
            'relative-no-slash',
        ];

        foreach ($blockedByDefault as $location) {
            try {
                $responder->redirect($location);
                self::fail(sprintf('Expected redirect to block "%s".', $location));
            } catch (ThemeException $exception) {
                self::assertStringContainsString('Unsafe redirect location', $exception->getMessage());
            }
        }

        // External allowed ONLY when explicitly opted in
        $external = $responder->redirect('https://example.com/docs', status: 302, allowExternal: true);
        self::assertSame(302, $external->getStatusCode());
        self::assertSame('https://example.com/docs', $external->getHeaderLine('Location'));

        // Still blocks unsafe schemes & protocol-relative even with allowExternal: true
        foreach (['//evil.example', 'javascript:alert(1)', 'https://example.com/bad path'] as $stillBad) {
            try {
                $responder->redirect($stillBad, allowExternal: true);
                self::fail(sprintf('Expected external redirect to block "%s".', $stillBad));
            } catch (ThemeException $exception) {
                self::assertStringContainsString('Unsafe redirect location', $exception->getMessage());
            }
        }
    }

    public function testHtmlAutoInjectsCurrentPathAndAllowsCallerContextOverride(): void
    {
        $templateDir = sys_get_temp_dir() . '/phrame-theme-html-' . bin2hex(random_bytes(6));
        mkdir($templateDir, 0o777, true);

        try {
            file_put_contents($templateDir . '/page.html.twig', 'path={{ current_path }}');

            $renderer = new TwigTemplateRenderer(baseTemplatesDir: $templateDir);
            $responder = new HtmlResponder($renderer, $this->psr17, $this->psr17);

            // Default current_path is '/' under strict_variables: true
            $defaultResp = $responder->html('page.html.twig');
            self::assertSame(200, $defaultResp->getStatusCode());
            self::assertSame('path=/', (string) $defaultResp->getBody());

            // Explicit $currentPath is exposed in Twig
            $explicitResp = $responder->html('page.html.twig', [], 200, '/species');
            self::assertSame(200, $explicitResp->getStatusCode());
            self::assertSame('path=/species', (string) $explicitResp->getBody());

            // Explicit $context['current_path'] wins over auto-injected value
            $overrideResp = $responder->html('page.html.twig', ['current_path' => '/override'], 200, '/species');
            self::assertSame(200, $overrideResp->getStatusCode());
            self::assertSame('path=/override', (string) $overrideResp->getBody());

            // notFound() propagates default, explicit, and overridden current_path
            $notFoundDefault = $responder->notFound('page.html.twig');
            self::assertSame(404, $notFoundDefault->getStatusCode());
            self::assertSame('path=/', (string) $notFoundDefault->getBody());

            $notFoundExplicit = $responder->notFound('page.html.twig', [], '/missing-species');
            self::assertSame(404, $notFoundExplicit->getStatusCode());
            self::assertSame('path=/missing-species', (string) $notFoundExplicit->getBody());

            $notFoundOverride = $responder->notFound('page.html.twig', ['current_path' => '/custom-404'], '/missing-species');
            self::assertSame(404, $notFoundOverride->getStatusCode());
            self::assertSame('path=/custom-404', (string) $notFoundOverride->getBody());
        } finally {
            @unlink($templateDir . '/page.html.twig');
            @rmdir($templateDir);
        }
    }

    public function testRedirectRejectsNon3xxStatusCode(): void
    {
        $renderer = new class implements TemplateRendererInterface {
            public function render(string $template, array $context = []): string
            {
                return '';
            }
        };
        $responder = new HtmlResponder($renderer, $this->psr17, $this->psr17);

        $this->expectException(ThemeException::class);
        $this->expectExceptionMessage('Redirect status code must be a 3xx HTTP status, got 200.');

        $responder->redirect('/home', status: 200);
    }
}
