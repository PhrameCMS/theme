<?php

declare(strict_types=1);

namespace PhrameCms\Theme\Bridge;

use Closure;
use PhrameCms\Theme\Contract\TemplateFilterDefinition;
use PhrameCms\Theme\Contract\TemplateFilterProviderInterface;
use PhrameCms\Theme\Contract\TemplateNamespaceProviderInterface;
use PhrameCms\Theme\Contract\ThemeAwareTemplateRendererInterface;
use PhrameCms\Theme\Exception\TemplateException;
use Twig\Environment;
use Twig\Error\Error as TwigError;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;

/**
 * Internal Twig Anti-Corruption Layer implementing {@see ThemeAwareTemplateRendererInterface}.
 *
 * Twig types are strictly encapsulated inside this bridge and never exposed in
 * any public contract or method signature.
 */
final class TwigTemplateRenderer implements ThemeAwareTemplateRendererInterface
{
    public const string NAMESPACE_PATTERN = '/\A[a-z][a-z0-9_]*\z/';
    public const string DEFAULT_SCOPE = 'site';

    private readonly ?string $baseTemplatesDir;
    private readonly ?string $baseNamespace;
    private readonly string $scope;

    /** @var list<string> */
    private readonly array $projectOverridePaths;

    /** @var list<string> */
    private readonly array $staticTemplatePaths;

    /** @var array<string, string> */
    private readonly array $namespaces;

    /** @var list<TemplateFilterDefinition> */
    private readonly array $scopedFilters;

    private readonly ?string $cacheDir;
    private readonly bool $debug;

    /** @var (Closure(): list<string>)|null */
    private readonly ?Closure $activeThemePathsResolver;

    /** @var array<string, Environment> */
    private array $environments = [];

    /**
     * @param string|list<string>|null $templatePaths
     * @param array<string, string> $namespaces
     * @param list<TemplateNamespaceProviderInterface> $namespaceProviders
     * @param list<string> $projectOverridePaths
     * @param list<TemplateFilterProviderInterface> $filterProviders
     * @param list<TemplateFilterDefinition> $filters
     * @param (Closure(): list<string>)|null $activeThemePathsResolver
     *
     * @throws TemplateException
     */
    public function __construct(
        string|array|null $templatePaths = null,
        ?string $cacheDir = null,
        bool $debug = false,
        ?string $baseTemplatesDir = null,
        ?string $baseNamespace = null,
        string $scope = self::DEFAULT_SCOPE,
        ?Closure $activeThemePathsResolver = null,
        array $namespaces = [],
        array $namespaceProviders = [],
        array $projectOverridePaths = [],
        array $filterProviders = [],
        array $filters = [],
    ) {
        if (preg_match(TemplateFilterDefinition::NAME_PATTERN, $scope) !== 1) {
            throw new TemplateException(sprintf(
                'Invalid renderer scope "%s": must match %s.',
                $scope,
                TemplateFilterDefinition::NAME_PATTERN,
            ));
        }

        if ($baseTemplatesDir !== null && trim($baseTemplatesDir) === '') {
            throw new TemplateException('Base template directory must be a non-empty string or null.');
        }

        if ($baseNamespace !== null) {
            if (preg_match(self::NAMESPACE_PATTERN, $baseNamespace) !== 1) {
                throw new TemplateException(sprintf(
                    'Invalid base template namespace "%s": must match %s.',
                    $baseNamespace,
                    self::NAMESPACE_PATTERN,
                ));
            }

            if ($baseTemplatesDir === null) {
                throw new TemplateException(sprintf(
                    'Base template namespace "%s" requires a non-null base template directory.',
                    $baseNamespace,
                ));
            }
        }

        if ($cacheDir !== null && trim($cacheDir) === '') {
            throw new TemplateException('Template cache directory must be a non-empty path or null.');
        }

        $normalizedNamespaces = self::normalizeNamespaces($namespaces, $namespaceProviders, $baseNamespace);
        $scopedFilters = self::resolveScopedFilters($scope, $filters, $filterProviders);
        $validatedOverridePaths = self::validatePaths($projectOverridePaths);

        $this->baseTemplatesDir = $baseTemplatesDir;
        $this->baseNamespace = $baseNamespace;
        $this->scope = $scope;
        $this->cacheDir = $cacheDir;
        $this->debug = $debug;
        $this->activeThemePathsResolver = $activeThemePathsResolver;
        $this->namespaces = $normalizedNamespaces;
        $this->scopedFilters = $scopedFilters;

        if ($activeThemePathsResolver !== null) {
            $this->projectOverridePaths = [
                ...$validatedOverridePaths,
                ...self::validatePaths($templatePaths),
            ];
            $this->staticTemplatePaths = [];

            return;
        }

        $this->projectOverridePaths = $validatedOverridePaths;
        $this->staticTemplatePaths = self::buildLayeredPaths(
            [...$validatedOverridePaths, ...self::validatePaths($templatePaths)],
            $baseTemplatesDir,
        );
        $cacheKey = self::cacheKey($this->staticTemplatePaths);
        $this->environments[$cacheKey] = self::createEnvironment(
            paths: $this->staticTemplatePaths,
            baseTemplatesDir: $baseTemplatesDir,
            baseNamespace: $baseNamespace,
            cacheDir: $cacheDir,
            debug: $debug,
            projectOverridePaths: $this->projectOverridePaths,
            namespaces: $normalizedNamespaces,
            filters: $scopedFilters,
        );
    }

    /**
     * Builds a renderer with layered template resolution order:
     * `[...$projectOverridePaths, ...$activeThemePaths, ...$baseTemplatesDir]`.
     *
     * @param list<string> $projectOverridePaths
     * @param list<string> $activeThemePaths
     * @param array<string, string> $namespaces
     * @param list<TemplateNamespaceProviderInterface> $namespaceProviders
     * @param list<TemplateFilterProviderInterface> $filterProviders
     * @param list<TemplateFilterDefinition> $filters
     *
     * @throws TemplateException
     */
    public static function fromLayers(
        array $projectOverridePaths = [],
        array $activeThemePaths = [],
        ?string $baseTemplatesDir = null,
        ?string $baseNamespace = null,
        string $scope = self::DEFAULT_SCOPE,
        ?string $cacheDir = null,
        bool $debug = false,
        array $namespaces = [],
        array $namespaceProviders = [],
        array $filterProviders = [],
        array $filters = [],
    ): self {
        $layeredPaths = [...$projectOverridePaths, ...$activeThemePaths];

        return new self(
            templatePaths: $layeredPaths === [] ? null : $layeredPaths,
            cacheDir: $cacheDir,
            debug: $debug,
            baseTemplatesDir: $baseTemplatesDir,
            baseNamespace: $baseNamespace,
            scope: $scope,
            namespaces: $namespaces,
            namespaceProviders: $namespaceProviders,
            projectOverridePaths: $projectOverridePaths,
            filterProviders: $filterProviders,
            filters: $filters,
        );
    }

    /**
     * @param array<string, mixed> $context
     *
     * @throws TemplateException
     */
    public function render(string $template, array $context = []): string
    {
        return $this->renderResolved($template, $context, null);
    }

    /**
     * @param array<string, mixed> $context
     * @param list<string> $activeThemePaths
     *
     * @throws TemplateException
     */
    public function renderWithThemePaths(string $template, array $context = [], array $activeThemePaths = []): string
    {
        return $this->renderResolved($template, $context, $activeThemePaths);
    }

    public function scope(): string
    {
        return $this->scope;
    }

    /**
     * @param array<string, mixed> $context
     * @param list<string>|null $activeThemePaths
     *
     * @throws TemplateException
     */
    private function renderResolved(string $template, array $context, ?array $activeThemePaths): string
    {
        if (trim($template) === '') {
            throw new TemplateException('Template name must be a non-empty string.');
        }

        $twig = $this->resolveEnvironment($activeThemePaths);

        try {
            return $twig->render($template, $context);
        } catch (TwigError $exception) {
            throw new TemplateException(
                sprintf('Failed to render template "%s": %s', $template, $exception->getMessage()),
                0,
                $exception,
            );
        }
    }

    /**
     * @param list<string>|null $activeThemePaths
     *
     * @throws TemplateException
     */
    private function resolveEnvironment(?array $activeThemePaths = null): Environment
    {
        if ($activeThemePaths === null && $this->activeThemePathsResolver === null) {
            $cacheKey = self::cacheKey($this->staticTemplatePaths);

            return $this->environments[$cacheKey];
        }

        $resolvedThemePaths = $activeThemePaths !== null
            ? self::validatePaths($activeThemePaths)
            : self::validatePaths(($this->activeThemePathsResolver)());

        $paths = self::buildLayeredPaths(
            [...$this->projectOverridePaths, ...$resolvedThemePaths],
            $this->baseTemplatesDir,
        );
        $cacheKey = self::cacheKey($paths);

        if (!isset($this->environments[$cacheKey])) {
            $this->environments[$cacheKey] = self::createEnvironment(
                paths: $paths,
                baseTemplatesDir: $this->baseTemplatesDir,
                baseNamespace: $this->baseNamespace,
                cacheDir: $this->cacheDir,
                debug: $this->debug,
                projectOverridePaths: $this->projectOverridePaths,
                namespaces: $this->namespaces,
                filters: $this->scopedFilters,
            );
        }

        return $this->environments[$cacheKey];
    }

    /**
     * @param list<string> $paths
     * @param list<string> $projectOverridePaths
     * @param array<string, string> $namespaces
     * @param list<TemplateFilterDefinition> $filters
     *
     * @throws TemplateException
     */
    private static function createEnvironment(
        array $paths,
        ?string $baseTemplatesDir,
        ?string $baseNamespace,
        ?string $cacheDir,
        bool $debug,
        array $projectOverridePaths = [],
        array $namespaces = [],
        array $filters = [],
    ): Environment {
        try {
            $loader = new FilesystemLoader($paths);

            if ($baseTemplatesDir !== null && $baseNamespace !== null) {
                $loader->addPath($baseTemplatesDir, $baseNamespace);
            }

            foreach ($namespaces as $namespace => $directory) {
                foreach ($projectOverridePaths as $overridePath) {
                    $moduleOverrideDir = self::canonicalPathKey($overridePath) . '/modules/' . $namespace;
                    if (is_dir($moduleOverrideDir)) {
                        $loader->addPath($moduleOverrideDir, $namespace);
                    }
                }

                $loader->addPath($directory, $namespace);
            }
        } catch (TwigError $exception) {
            throw new TemplateException(
                sprintf('Failed to initialize template loader: %s', $exception->getMessage()),
                0,
                $exception,
            );
        }

        $environment = new Environment($loader, [
            'autoescape' => 'html',
            'strict_variables' => true,
            'debug' => $debug,
            'cache' => $cacheDir ?? false,
        ]);

        foreach ($filters as $filter) {
            $options = $filter->isSafeHtml ? ['is_safe' => ['html']] : [];
            $environment->addFilter(new TwigFilter($filter->name, $filter->callable, $options));
        }

        return $environment;
    }

    /**
     * @param array<string, string> $namespaces
     * @param list<TemplateNamespaceProviderInterface> $namespaceProviders
     *
     * @return array<string, string>
     *
     * @throws TemplateException
     */
    private static function normalizeNamespaces(
        array $namespaces,
        array $namespaceProviders,
        ?string $reservedBaseNamespace,
    ): array {
        $normalized = [];

        foreach ($namespaces as $namespace => $directory) {
            self::registerValidatedNamespace($normalized, $namespace, $directory, $reservedBaseNamespace);
        }

        foreach ($namespaceProviders as $provider) {
            foreach ($provider->namespaces() as $namespace => $directory) {
                self::registerValidatedNamespace($normalized, $namespace, $directory, $reservedBaseNamespace);
            }
        }

        return $normalized;
    }

    /**
     * @param array<string, string> $normalized
     *
     * @throws TemplateException
     */
    private static function registerValidatedNamespace(
        array &$normalized,
        string $namespace,
        string $directory,
        ?string $reservedBaseNamespace,
    ): void {
        if (preg_match(self::NAMESPACE_PATTERN, $namespace) !== 1) {
            throw new TemplateException(sprintf(
                'Invalid template namespace "%s": must match %s.',
                $namespace,
                self::NAMESPACE_PATTERN,
            ));
        }

        if ($reservedBaseNamespace !== null && $namespace === $reservedBaseNamespace) {
            throw new TemplateException(sprintf(
                'Template namespace "%s" is reserved.',
                $namespace,
            ));
        }

        if (array_key_exists($namespace, $normalized)) {
            throw new TemplateException(sprintf(
                'Duplicate template namespace "%s".',
                $namespace,
            ));
        }

        if (trim($directory) === '') {
            throw new TemplateException(sprintf(
                'Template namespace "%s" directory must be a non-empty string.',
                $namespace,
            ));
        }

        if (!is_dir($directory)) {
            throw new TemplateException(sprintf(
                'Template namespace "%s" directory "%s" must be an existing directory.',
                $namespace,
                $directory,
            ));
        }

        $normalized[$namespace] = $directory;
    }

    /**
     * @param list<TemplateFilterDefinition> $filters
     * @param list<TemplateFilterProviderInterface> $filterProviders
     *
     * @return list<TemplateFilterDefinition>
     *
     * @throws TemplateException
     */
    private static function resolveScopedFilters(
        string $scope,
        array $filters,
        array $filterProviders,
    ): array {
        $resolved = [];
        $seen = [];

        $all = $filters;
        foreach ($filterProviders as $provider) {
            foreach ($provider->filters() as $filter) {
                $all[] = $filter;
            }
        }

        foreach ($all as $filter) {
            if (!$filter->appliesToScope($scope)) {
                continue;
            }

            if (isset($seen[$filter->name])) {
                throw new TemplateException(sprintf(
                    'Duplicate template filter "%s" in scope "%s".',
                    $filter->name,
                    $scope,
                ));
            }

            $seen[$filter->name] = true;
            $resolved[] = $filter;
        }

        return $resolved;
    }

    /**
     * @param string|list<string>|null $templatePaths
     *
     * @return list<string>
     *
     * @throws TemplateException
     */
    private static function validatePaths(string|array|null $templatePaths): array
    {
        if ($templatePaths === null) {
            return [];
        }

        $rawPaths = is_string($templatePaths) ? [$templatePaths] : $templatePaths;
        $validated = [];

        foreach ($rawPaths as $path) {
            if (trim($path) === '') {
                throw new TemplateException('Template directory path must be a non-empty string.');
            }

            $validated[] = $path;
        }

        return $validated;
    }

    /**
     * @param list<string> $paths
     *
     * @return list<string>
     */
    private static function buildLayeredPaths(array $paths, ?string $baseTemplatesDir): array
    {
        $normalized = [];
        $seen = [];

        foreach ($paths as $path) {
            $key = self::canonicalPathKey($path);
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $normalized[] = $path;
            }
        }

        if ($baseTemplatesDir !== null) {
            $baseKey = self::canonicalPathKey($baseTemplatesDir);
            if (!isset($seen[$baseKey])) {
                $normalized[] = $baseTemplatesDir;
            }
        }

        return $normalized;
    }

    /**
     * @param list<string> $paths
     */
    private static function cacheKey(array $paths): string
    {
        return 'paths:' . implode("\0", $paths);
    }

    private static function canonicalPathKey(string $path): string
    {
        $trimmed = rtrim($path, '/\\');

        return $trimmed === '' ? $path : $trimmed;
    }
}
