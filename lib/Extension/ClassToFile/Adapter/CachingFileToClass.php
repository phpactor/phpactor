<?php

namespace Phpactor\Extension\ClassToFile\Adapter;

use Phpactor\ClassFileConverter\Domain\ClassNameCandidates;
use Phpactor\ClassFileConverter\Domain\FilePath;
use Phpactor\ClassFileConverter\Domain\FileToClass;

/**
 * Remembers the class name candidates per file path.
 *
 * Only use this for converters whose result depends solely on the path,
 * e.g. the composer one: it iterates the whole class map on every call,
 * which is slow for projects with an optimized autoloader.
 */
final class CachingFileToClass implements FileToClass
{
    /**
     * @var array<string,ClassNameCandidates>
     */
    private array $cache = [];

    public function __construct(
        private FileToClass $inner,
        private int $maxEntries = 1000,
    ) {
    }

    public function fileToClassCandidates(FilePath $filePath): ClassNameCandidates
    {
        $key = (string) $filePath;
        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }

        if (count($this->cache) >= $this->maxEntries) {
            array_shift($this->cache);
        }

        return $this->cache[$key] = $this->inner->fileToClassCandidates($filePath);
    }
}
