<?php

declare(strict_types=1);

namespace PhrameCms\Theme\Contract;

use Closure;
use PhrameCms\Theme\Exception\ThemeException;

final readonly class TemplateFilterDefinition
{
    public const string NAME_PATTERN = '/\A[a-z][a-z0-9_]*\z/';

    public Closure $callable;

    /**
     * @param callable $callable
     * @param list<string> $scopes Empty list applies to all renderer scopes; e.g. ['admin'] or ['site'].
     *
     * @throws ThemeException
     */
    public function __construct(
        public string $name,
        callable $callable,
        public bool $isSafeHtml = false,
        public array $scopes = [],
    ) {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new ThemeException(sprintf('Invalid template filter name "%s".', $name));
        }

        foreach ($scopes as $scope) {
            if (preg_match(self::NAME_PATTERN, $scope) !== 1) {
                throw new ThemeException(sprintf('Invalid template filter scope "%s".', $scope));
            }
        }

        $this->callable = Closure::fromCallable($callable);
    }

    public function appliesToScope(string $scope): bool
    {
        return $this->scopes === [] || in_array($scope, $this->scopes, true);
    }
}
