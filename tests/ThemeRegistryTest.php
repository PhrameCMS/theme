<?php

declare(strict_types=1);

namespace PhrameCms\Theme\Tests;

use PhrameCms\Theme\Contract\SiteThemeInterface;
use PhrameCms\Theme\Exception\ThemeException;
use PhrameCms\Theme\ThemeRegistry;
use PHPUnit\Framework\TestCase;

final class ThemeRegistryTest extends TestCase
{
    public function testEmptyRegistryWithoutFallback(): void
    {
        /** @var ThemeRegistry<SiteThemeInterface> $registry */
        $registry = new ThemeRegistry();

        self::assertTrue($registry->isEmpty());
        self::assertSame([], $registry->all());
        self::assertFalse($registry->has('canine'));
        self::assertNull($registry->resolve(null));
        self::assertNull($registry->resolve('canine'));

        $default = self::makeTheme('fallback');
        self::assertSame($default, $registry->resolveOrDefault('missing', $default));
    }

    public function testResolvesByIdOrFirstRegisteredWhenNoFallback(): void
    {
        $first = self::makeTheme('first_theme');
        $second = self::makeTheme('second_theme');

        $registry = new ThemeRegistry([$first, $second]);

        self::assertFalse($registry->isEmpty());
        self::assertSame([$first, $second], $registry->all());
        self::assertTrue($registry->has('first_theme'));
        self::assertTrue($registry->has('second_theme'));
        self::assertSame($second, $registry->get('second_theme'));
        self::assertSame($second, $registry->resolve('second_theme'));
        self::assertSame($first, $registry->resolve(null));
        self::assertSame($first, $registry->resolve('unknown'));
        self::assertSame($first, $registry->resolveOrDefault('unknown', $second));
    }

    public function testFallbackThemeIsPrependedAndUsedOnMiss(): void
    {
        $custom = self::makeTheme('custom');
        $fallback = self::makeTheme('default');

        $registry = new ThemeRegistry([$custom], fallbackTheme: $fallback);

        self::assertSame([$fallback, $custom], $registry->all());
        self::assertTrue($registry->has('default'));
        self::assertSame($fallback, $registry->get('default'));
        self::assertSame($custom, $registry->resolve('custom'));
        self::assertSame($fallback, $registry->resolve('unknown'));
        self::assertSame($fallback, $registry->resolve(null));
    }

    public function testRegisteredThemeWithSameIdAsFallbackOverridesFallback(): void
    {
        $overrideDefault = self::makeTheme('default', label: 'Override Default');
        $fallback = self::makeTheme('default', label: 'Built-in Default');

        $registry = new ThemeRegistry([$overrideDefault], fallbackTheme: $fallback);

        self::assertCount(1, $registry->all());
        self::assertSame($overrideDefault, $registry->get('default'));
        self::assertSame($overrideDefault, $registry->resolve('unknown'));
    }

    public function testGetThrowsOnUnknownTheme(): void
    {
        $registry = new ThemeRegistry([self::makeTheme('alpha')]);

        $this->expectException(ThemeException::class);
        $this->expectExceptionMessage('Unknown theme "beta".');

        $registry->get('beta');
    }

    public function testRejectsInvalidThemeId(): void
    {
        $this->expectException(ThemeException::class);
        $this->expectExceptionMessage('Invalid theme ID "Bad-Theme"');

        new ThemeRegistry([self::makeTheme('Bad-Theme')]);
    }

    public function testRejectsDuplicateThemeIds(): void
    {
        $this->expectException(ThemeException::class);
        $this->expectExceptionMessage('Duplicate theme ID "alpha".');

        new ThemeRegistry([self::makeTheme('alpha'), self::makeTheme('alpha')]);
    }

    public function testRejectsExternalOrUnsafeStylesheetUrls(): void
    {
        $badUrls = [
            'https://evil.example/style.css',
            'http://evil.example/style.css',
            '//evil.example/style.css',
            '/\\evil.example/style.css',
            'relative/style.css',
            '/',
            "/theme/assets/a.css\nInjected: 1",
        ];

        foreach ($badUrls as $url) {
            try {
                new ThemeRegistry([self::makeTheme('alpha', stylesheets: [$url])]);
                self::fail(sprintf('Expected ThemeException for stylesheet URL "%s".', $url));
            } catch (ThemeException $exception) {
                self::assertStringContainsString('Invalid stylesheet URL', $exception->getMessage());
            }
        }
    }

    public function testRejectsExternalOrUnsafeScriptUrls(): void
    {
        $this->expectException(ThemeException::class);
        $this->expectExceptionMessage('Invalid script URL "//evil.example/x.js" in theme "alpha"');

        new ThemeRegistry([self::makeTheme('alpha', scripts: ['//evil.example/x.js'])]);
    }

    public function testRejectsInvalidFallbackThemeUrls(): void
    {
        $this->expectException(ThemeException::class);
        $this->expectExceptionMessage('Invalid stylesheet URL "https://cdn.example/a.css"');

        new ThemeRegistry([], fallbackTheme: self::makeTheme('default', stylesheets: ['https://cdn.example/a.css']));
    }

    /**
     * @param list<string> $stylesheets
     * @param list<string> $scripts
     */
    private static function makeTheme(
        string $id,
        string $label = 'Theme',
        array $stylesheets = ['/theme/assets/site.css'],
        array $scripts = ['/theme/assets/site.js'],
    ): SiteThemeInterface {
        return new readonly class ($id, $label, $stylesheets, $scripts) implements SiteThemeInterface {
            /**
             * @param list<string> $stylesheets
             * @param list<string> $scripts
             */
            public function __construct(
                private string $id,
                private string $label,
                private array $stylesheets,
                private array $scripts,
            ) {}

            public function id(): string
            {
                return $this->id;
            }

            public function label(): string
            {
                return $this->label;
            }

            public function templatePaths(): array
            {
                return [];
            }

            public function assets(): array
            {
                return [];
            }

            public function stylesheets(): array
            {
                return $this->stylesheets;
            }

            public function scripts(): array
            {
                return $this->scripts;
            }

            public function variables(): array
            {
                return [];
            }
        };
    }
}
