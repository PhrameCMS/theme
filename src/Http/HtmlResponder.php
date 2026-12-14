<?php

declare(strict_types=1);

namespace PhrameCms\Theme\Http;

use PhrameCms\Routing\Http\SafeUrlValidator;
use PhrameCms\Theme\Asset\AssetRegistry;
use PhrameCms\Theme\Config\SiteSettingsResolver;
use PhrameCms\Theme\Contract\HtmlResponderInterface;
use PhrameCms\Theme\Contract\TemplateRendererInterface;
use PhrameCms\Theme\Contract\ThemeAwareTemplateRendererInterface;
use PhrameCms\Theme\Exception\ThemeException;
use PhrameCms\Theme\ThemeModule;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

final readonly class HtmlResponder implements HtmlResponderInterface
{
    public const string HTML_CONTENT_TYPE = 'text/html; charset=utf-8';

    private string $defaultSiteName;

    public function __construct(
        private TemplateRendererInterface $renderer,
        private ResponseFactoryInterface $responseFactory,
        private StreamFactoryInterface $streamFactory,
        private ?SiteSettingsResolver $settingsResolver = null,
        private ?AssetRegistry $assetRegistry = null,
        string $defaultSiteName = ThemeModule::DEFAULT_SITE_NAME,
    ) {
        $trimmed = trim($defaultSiteName);
        $this->defaultSiteName = $trimmed !== '' ? $trimmed : ThemeModule::DEFAULT_SITE_NAME;
    }

    /**
     * @param array<string, mixed> $context
     */
    public function html(
        string $template,
        array $context = [],
        int $status = 200,
        ?string $currentPath = null,
    ): ResponseInterface {
        $effectivePath = $currentPath ?? '/';
        [$themeContext, $activeThemePaths] = $this->resolveThemePresentation($effectivePath);
        $mergedContext = array_merge(
            [
                'theme' => $themeContext,
                'current_path' => $effectivePath,
            ],
            $context,
        );

        $body = $activeThemePaths !== null && $this->renderer instanceof ThemeAwareTemplateRendererInterface
            ? $this->renderer->renderWithThemePaths($template, $mergedContext, $activeThemePaths)
            : $this->renderer->render($template, $mergedContext);

        return $this->responseFactory
            ->createResponse($status)
            ->withHeader('Content-Type', self::HTML_CONTENT_TYPE)
            ->withBody($this->streamFactory->createStream($body));
    }

    /**
     * @param array<string, mixed> $context
     */
    public function notFound(
        string $template,
        array $context = [],
        ?string $currentPath = null,
    ): ResponseInterface {
        return $this->html($template, $context, 404, $currentPath);
    }

    /**
     * @throws ThemeException
     */
    public function redirect(
        string $location,
        int $status = 302,
        bool $allowExternal = false,
    ): ResponseInterface {
        if ($status < 300 || $status > 399) {
            throw new ThemeException(sprintf(
                'Redirect status code must be a 3xx HTTP status, got %d.',
                $status,
            ));
        }

        $isValid = $allowExternal
            ? SafeUrlValidator::isSafeUrl($location)
            : SafeUrlValidator::isSafeRelativePath($location);

        if (!$isValid) {
            throw new ThemeException(sprintf(
                'Unsafe redirect location "%s".',
                $location,
            ));
        }

        return $this->responseFactory
            ->createResponse($status)
            ->withHeader('Location', $location);
    }

    /**
     * @return array{
     *     0: array{
     *         id: ?string,
     *         label: ?string,
     *         site_name: string,
     *         stylesheets: list<string>,
     *         scripts: list<string>,
     *         variables: array<string, mixed>,
     *     },
     *     1: list<string>|null,
     * }
     */
    private function resolveThemePresentation(string $effectivePath): array
    {
        $theme = null;
        $siteName = $this->defaultSiteName;
        $activeThemePaths = null;

        if ($this->settingsResolver !== null) {
            $settings = $this->settingsResolver->settings();
            $siteName = $settings->siteName;
            $theme = $this->settingsResolver->resolveTheme($settings);
            if ($theme !== null) {
                $activeThemePaths = $theme->templatePaths();
            }
        }

        $stylesheets = $theme !== null ? $theme->stylesheets() : [];
        $scripts = $theme !== null ? $theme->scripts() : [];

        if ($this->assetRegistry !== null) {
            foreach ($this->assetRegistry->stylesheetsForPath($effectivePath) as $url) {
                if (!in_array($url, $stylesheets, true)) {
                    $stylesheets[] = $url;
                }
            }

            foreach ($this->assetRegistry->scriptsForPath($effectivePath) as $url) {
                if (!in_array($url, $scripts, true)) {
                    $scripts[] = $url;
                }
            }
        }

        return [
            [
                'id' => $theme?->id(),
                'label' => $theme?->label(),
                'site_name' => $siteName,
                'stylesheets' => $stylesheets,
                'scripts' => $scripts,
                'variables' => $theme !== null ? $theme->variables() : [],
            ],
            $activeThemePaths,
        ];
    }
}
