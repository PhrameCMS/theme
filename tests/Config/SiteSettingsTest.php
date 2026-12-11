<?php

declare(strict_types=1);

namespace PhrameCms\Theme\Tests\Config;

use PhrameCms\Config\Contract\ConfigStorageInterface;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Theme\Config\SiteSettings;
use PhrameCms\Theme\Config\SiteSettingsResolver;
use PhrameCms\Theme\Config\SiteSettingsSchemaProvider;
use PhrameCms\Theme\Contract\SiteThemeInterface;
use PhrameCms\Theme\ThemeModule;
use PhrameCms\Theme\ThemeRegistry;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SiteSettingsTest extends TestCase
{
    public function testSchemaProviderValidatesAndRejectsPayloads(): void
    {
        $provider = new SiteSettingsSchemaProvider();
        self::assertSame('site.settings', $provider->prefix());

        $schema = $provider->schema();
        $validator = new JsonSchemaValidator();

        self::assertTrue($validator->validate(['theme' => null, 'site_name' => 'Canine Compass'], $schema)->isValid());
        self::assertTrue($validator->validate(['theme' => 'canine_compass', 'site_name' => 'My Site'], $schema)->isValid());
        self::assertTrue($validator->validate([], $schema)->isValid());

        self::assertFalse($validator->validate(['theme' => 'Bad-Theme'], $schema)->isValid());
        self::assertFalse($validator->validate(['site_name' => ''], $schema)->isValid());
        self::assertFalse($validator->validate(['site_name' => str_repeat('a', 101)], $schema)->isValid());
        self::assertFalse($validator->validate(['unknown_key' => true], $schema)->isValid());
    }

    public function testResolverWithoutConfigStorageUsesDefaults(): void
    {
        $theme = self::makeTheme('canine');
        $registry = new ThemeRegistry([$theme]);

        $resolver = new SiteSettingsResolver(
            themeRegistry: $registry,
            configStorage: null,
            defaultTheme: '  canine  ',
            defaultSiteName: '  Canine Compass  ',
        );

        $settings = $resolver->settings();
        self::assertSame('canine', $settings->theme);
        self::assertSame('Canine Compass', $settings->siteName);
        self::assertSame($theme, $resolver->activeTheme());
        self::assertSame('Canine Compass', $resolver->siteName());
    }

    public function testResolverNormalizesBlankDefaults(): void
    {
        /** @var ThemeRegistry<SiteThemeInterface> $registry */
        $registry = new ThemeRegistry();

        $resolver = new SiteSettingsResolver(
            themeRegistry: $registry,
            configStorage: null,
            defaultTheme: '   ',
            defaultSiteName: '   ',
        );

        $settings = $resolver->settings();
        self::assertNull($settings->theme);
        self::assertSame(ThemeModule::DEFAULT_SITE_NAME, $settings->siteName);
        self::assertNull($resolver->activeTheme());
    }

    public function testResolverReadsStoredConfigAndFallsBackGracefullyOnErrors(): void
    {
        $alpha = self::makeTheme('alpha');
        $beta = self::makeTheme('beta');
        $registry = new ThemeRegistry([$alpha, $beta]);

        $storage = new class implements ConfigStorageInterface {
            /** @var array<string, mixed>|null */
            public ?array $data = null;
            public bool $shouldThrow = false;

            public function exists(string $name): bool
            {
                return $this->data !== null;
            }

            public function read(string $name): ?array
            {
                if ($this->shouldThrow) {
                    throw new RuntimeException('Storage unavailable.');
                }

                return $this->data;
            }

            public function write(string $name, array $data): void {}

            public function delete(string $name): void {}

            public function listAll(string $prefix = ''): array
            {
                return [];
            }

            public function readAll(string $prefix = ''): array
            {
                return [];
            }
        };

        $resolver = new SiteSettingsResolver(
            themeRegistry: $registry,
            configStorage: $storage,
            defaultTheme: 'alpha',
            defaultSiteName: 'Default Site',
        );

        // Null stored -> defaults
        self::assertSame($alpha, $resolver->activeTheme());
        self::assertSame('Default Site', $resolver->siteName());

        // Stored values -> active switches live
        $storage->data = ['theme' => ' beta ', 'site_name' => ' Live Site '];
        self::assertEquals(new SiteSettings(theme: 'beta', siteName: 'Live Site'), $resolver->settings());
        self::assertSame($beta, $resolver->activeTheme());

        // Blank stored values -> fallback to constructor defaults
        $storage->data = ['theme' => '   ', 'site_name' => ''];
        self::assertEquals(new SiteSettings(theme: 'alpha', siteName: 'Default Site'), $resolver->settings());

        // Exception from storage -> graceful fallback
        $storage->shouldThrow = true;
        self::assertEquals(new SiteSettings(theme: 'alpha', siteName: 'Default Site'), $resolver->settings());
    }

    private static function makeTheme(string $id): SiteThemeInterface
    {
        return new readonly class ($id) implements SiteThemeInterface {
            public function __construct(private string $id) {}

            public function id(): string
            {
                return $this->id;
            }

            public function label(): string
            {
                return ucfirst($this->id);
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
}
