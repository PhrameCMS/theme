<?php

declare(strict_types=1);

namespace PhrameCms\Theme\Tests;

use Composer\Autoload\ClassLoader;
use PhrameCms\Core\Kernel;
use PhrameCms\Routing\RoutingModule;
use PHPUnit\Framework\TestCase;
use Twig\Environment;

final class BootstrapSmokeTest extends TestCase
{
    public function testPsr4AutoloadingIsConfigured(): void
    {
        self::assertTrue(class_exists(self::class));

        $vendorDir = realpath(dirname(__DIR__) . '/vendor');
        self::assertNotFalse($vendorDir);

        $loaders = ClassLoader::getRegisteredLoaders();
        self::assertArrayHasKey($vendorDir, $loaders);

        $prefixes = $loaders[$vendorDir]->getPrefixesPsr4();
        self::assertArrayHasKey('PhrameCms\\Theme\\', $prefixes);
        self::assertArrayHasKey('PhrameCms\\Theme\\Tests\\', $prefixes);

        $expectedSrc = realpath(dirname(__DIR__) . '/src');
        $expectedTests = realpath(dirname(__DIR__) . '/tests');
        self::assertNotFalse($expectedSrc);
        self::assertNotFalse($expectedTests);

        $srcPaths = array_map(
            static fn(string $path): string|false => realpath($path),
            $prefixes['PhrameCms\\Theme\\'],
        );
        $testsPaths = array_map(
            static fn(string $path): string|false => realpath($path),
            $prefixes['PhrameCms\\Theme\\Tests\\'],
        );

        self::assertContains($expectedSrc, $srcPaths);
        self::assertContains($expectedTests, $testsPaths);
    }

    public function testCoreRoutingAndTwigDependenciesAreAutoloadable(): void
    {
        self::assertTrue(class_exists(Kernel::class));
        self::assertTrue(class_exists(RoutingModule::class));
        self::assertTrue(class_exists(Environment::class));
    }
}
