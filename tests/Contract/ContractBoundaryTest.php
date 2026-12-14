<?php

declare(strict_types=1);

namespace PhrameCms\Theme\Tests\Contract;

use PhrameCms\Core\Exception\CoreException;
use PhrameCms\Theme\Asset\AssetRegistry;
use PhrameCms\Theme\Bridge\CommonMarkRenderer;
use PhrameCms\Theme\Bridge\MarkdownFilterProvider;
use PhrameCms\Theme\Bridge\TwigTemplateRenderer;
use PhrameCms\Theme\Config\SiteSettings;
use PhrameCms\Theme\Config\SiteSettingsResolver;
use PhrameCms\Theme\Config\SiteSettingsSchemaProvider;
use PhrameCms\Theme\Contract\AssetProviderInterface;
use PhrameCms\Theme\Contract\HtmlResponderInterface;
use PhrameCms\Theme\Contract\SiteAssetProviderInterface;
use PhrameCms\Theme\Contract\SiteTemplateNamespaceProviderInterface;
use PhrameCms\Theme\Contract\SiteThemeInterface;
use PhrameCms\Theme\Contract\TemplateFilterDefinition;
use PhrameCms\Theme\Contract\TemplateFilterProviderInterface;
use PhrameCms\Theme\Contract\TemplateNamespaceProviderInterface;
use PhrameCms\Theme\Contract\TemplateRendererInterface;
use PhrameCms\Theme\Contract\ThemeAwareTemplateRendererInterface;
use PhrameCms\Theme\Contract\ThemeInterface;
use PhrameCms\Theme\Exception\TemplateException;
use PhrameCms\Theme\Exception\ThemeException;
use PhrameCms\Theme\Http\HtmlResponder;
use PhrameCms\Theme\Http\StaticAssetResponder;
use PhrameCms\Theme\Routing\ThemeRouteProvider;
use PhrameCms\Theme\ThemeModule;
use PhrameCms\Theme\ThemeRegistry;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use SplFileInfo;

final class ContractBoundaryTest extends TestCase
{
    public function testZeroTwigLeakageOutsideBridgeDirectory(): void
    {
        $srcRoot = dirname(__DIR__, 2) . '/src';
        $bridgeDir = realpath($srcRoot . '/Bridge');
        self::assertNotFalse($bridgeDir);

        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcRoot));
        $checkedFiles = 0;

        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo || !$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $realPath = $file->getRealPath();
            self::assertNotFalse($realPath);

            if (str_starts_with($realPath, $bridgeDir . DIRECTORY_SEPARATOR)) {
                continue;
            }

            $contents = file_get_contents($realPath);
            self::assertIsString($contents);
            self::assertStringNotContainsString(
                'Twig\\',
                $contents,
                sprintf('File "%s" outside Bridge/ must not reference any Twig\\* types.', $realPath),
            );
            self::assertStringNotContainsString(
                'League\\CommonMark\\',
                $contents,
                sprintf('File "%s" outside Bridge/ must not reference any League\\CommonMark\\* types.', $realPath),
            );
            ++$checkedFiles;
        }

        self::assertGreaterThan(0, $checkedFiles);
    }

    public function testPublicSignaturesDoNotLeakTwigTypes(): void
    {
        $classes = [
            ThemeModule::class,
            ThemeRegistry::class,
            AssetRegistry::class,
            CommonMarkRenderer::class,
            MarkdownFilterProvider::class,
            TwigTemplateRenderer::class,
            SiteSettings::class,
            SiteSettingsSchemaProvider::class,
            SiteSettingsResolver::class,
            TemplateRendererInterface::class,
            ThemeAwareTemplateRendererInterface::class,
            TemplateNamespaceProviderInterface::class,
            SiteTemplateNamespaceProviderInterface::class,
            TemplateFilterDefinition::class,
            TemplateFilterProviderInterface::class,
            ThemeInterface::class,
            SiteThemeInterface::class,
            AssetProviderInterface::class,
            SiteAssetProviderInterface::class,
            HtmlResponderInterface::class,
            HtmlResponder::class,
            StaticAssetResponder::class,
            ThemeRouteProvider::class,
            ThemeException::class,
            TemplateException::class,
        ];

        foreach ($classes as $className) {
            $reflection = new ReflectionClass($className);
            foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                $returnType = $method->getReturnType();
                if ($returnType instanceof ReflectionNamedType) {
                    self::assertStringNotContainsString('Twig\\', $returnType->getName());
                    self::assertStringNotContainsString('League\\CommonMark\\', $returnType->getName());
                }

                foreach ($method->getParameters() as $parameter) {
                    $paramType = $parameter->getType();
                    if ($paramType instanceof ReflectionNamedType) {
                        self::assertStringNotContainsString('Twig\\', $paramType->getName());
                        self::assertStringNotContainsString('League\\CommonMark\\', $paramType->getName());
                    }
                }
            }
        }
    }

    public function testServiceTagsAndExceptionHierarchy(): void
    {
        self::assertSame('phrame.site_theme', SiteThemeInterface::SERVICE_TAG);
        self::assertSame('phrame.site_template_namespace', SiteTemplateNamespaceProviderInterface::SERVICE_TAG);
        self::assertSame('phrame.site_asset_provider', SiteAssetProviderInterface::SERVICE_TAG);
        self::assertSame('phrame.template_filter_provider', TemplateFilterProviderInterface::SERVICE_TAG);

        $templateException = new TemplateException('Render failed.');
        self::assertInstanceOf(ThemeException::class, $templateException);
        self::assertInstanceOf(CoreException::class, $templateException);
    }

    public function testTemplateFilterDefinitionValidationAndScoping(): void
    {
        $allScopes = new TemplateFilterDefinition(
            name: 'upper_text',
            callable: static fn(string $value): string => strtoupper($value),
        );
        self::assertSame('upper_text', $allScopes->name);
        self::assertFalse($allScopes->isSafeHtml);
        self::assertSame([], $allScopes->scopes);
        self::assertTrue($allScopes->appliesToScope('site'));
        self::assertTrue($allScopes->appliesToScope('admin'));
        self::assertSame('HI', ($allScopes->callable)('hi'));

        $adminOnly = new TemplateFilterDefinition(
            name: 'admin_badge',
            callable: static fn(string $value): string => '<span>' . $value . '</span>',
            isSafeHtml: true,
            scopes: ['admin'],
        );
        self::assertTrue($adminOnly->isSafeHtml);
        self::assertTrue($adminOnly->appliesToScope('admin'));
        self::assertFalse($adminOnly->appliesToScope('site'));
    }

    public function testTemplateFilterDefinitionRejectsInvalidName(): void
    {
        $this->expectException(ThemeException::class);
        $this->expectExceptionMessage('Invalid template filter name "Bad-Name".');

        new TemplateFilterDefinition(
            name: 'Bad-Name',
            callable: static fn(string $v): string => $v,
        );
    }

    public function testTemplateFilterDefinitionRejectsInvalidScope(): void
    {
        $this->expectException(ThemeException::class);
        $this->expectExceptionMessage('Invalid template filter scope "Admin!".');

        new TemplateFilterDefinition(
            name: 'valid_name',
            callable: static fn(string $v): string => $v,
            scopes: ['Admin!'],
        );
    }
}
