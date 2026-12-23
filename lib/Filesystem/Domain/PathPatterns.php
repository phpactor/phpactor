<?php

namespace Phpactor\Filesystem\Domain;

use Webmozart\Glob\Glob;

final class PathPatterns
{
    private const EVERYTHING_BELOW = '/**/*';

    /**
     * Whether files matching the pattern are included, most specific pattern first.
     *
     * @var array<string,bool>
     */
    private array $patterns = [];

    /**
     * @param array<string> $includePatterns
     * @param array<string> $excludePatterns
     */
    public function __construct(array $includePatterns = [], array $excludePatterns = [])
    {
        if ($includePatterns === []) {
            $includePatterns = [self::EVERYTHING_BELOW];
        }

        foreach ($includePatterns as $includePattern) {
            $this->patterns[$includePattern] = true;
        }
        foreach ($excludePatterns as $excludePattern) {
            $this->patterns[$excludePattern] = false;
        }

        // Sort map by keys so that more specific paths are getting matched first
        uksort($this->patterns, function (string $a, string $b) {
            $aIsDynamic = Glob::isDynamic($a);
            $bIsDynamic = Glob::isDynamic($b);
            if ($aIsDynamic !== $bIsDynamic) {
                return $aIsDynamic ? 1 : -1;
            }

            $partsA = explode(DIRECTORY_SEPARATOR, $a);
            $partsB = explode(DIRECTORY_SEPARATOR, $b);
            $countDiff = count($partsA) <=> count($partsB);
            if ($countDiff !== 0) {
                // Longer paths should come first
                return -$countDiff;
            }

            foreach ($partsA as $i => $pathPartA) {
                if ($pathPartA === '**' || $pathPartA === '*') {
                    return 1;
                }

                $compare = strcmp($pathPartA, $partsB[$i]);
                if ($compare !== 0) {
                    return $compare;
                }
            }
            // If none of the path segments were different, then they must be equal
            return 0;
        });
    }

    public function includesFile(string $path): bool
    {
        $path = $this->withoutScheme($path);

        foreach ($this->patterns as $pattern => $isIncluded) {
            if (Glob::match($path, $pattern)) {
                return $isIncluded;
            }
        }

        return false;
    }

    /**
     * Return true if no file below the directory can be included, i.e. there
     * is no need to descend into it.
     */
    public function excludesDirectory(string $path): bool
    {
        $path = $this->withoutScheme($path);

        foreach ($this->patterns as $pattern => $isIncluded) {
            if ($isIncluded) {
                // takes precedence over the remaining patterns and may match a file below
                return false;
            }

            if (!str_ends_with($pattern, self::EVERYTHING_BELOW)) {
                continue;
            }

            $directory = substr($pattern, 0, -strlen(self::EVERYTHING_BELOW));
            if ($directory === '' || Glob::match($path, $directory)) {
                return true;
            }
        }

        return false;
    }

    private function withoutScheme(string $path): string
    {
        $schemePos = strpos($path, '://');

        return $schemePos ? substr($path, $schemePos + 3) : $path;
    }
}
