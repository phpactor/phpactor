<?php

namespace Phpactor\Filesystem\Adapter\Simple;

use FilesystemIterator;
use Phpactor\Filesystem\Domain\FileListProvider;
use Phpactor\Filesystem\Domain\FileList;
use Phpactor\Filesystem\Domain\FilePath;
use Iterator;
use Phpactor\Filesystem\Domain\PathPatterns;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class SimpleFileListProvider implements FileListProvider
{
    public function __construct(
        private FilePath $path,
        private bool $followSymlinks = false,
        private ?PathPatterns $patterns = null,
    ) {
    }

    public function fileList(): FileList
    {
        return FileList::fromIterator(
            $this->createFileIterator(
                $this->path->uriAsString()
            )
        );
    }

    private function createFileIterator(string $path): Iterator
    {
        $path = $path ? $this->path->makeAbsoluteFromString($path)->uriAsString() : $this->path->uriAsString();
        $flags =
            FilesystemIterator::KEY_AS_PATHNAME |
            FilesystemIterator::CURRENT_AS_FILEINFO |
            FilesystemIterator::SKIP_DOTS;

        if ($this->followSymlinks) {
            $flags = $flags | FilesystemIterator::FOLLOW_SYMLINKS;
        }

        $files = new RecursiveDirectoryIterator($path, $flags);
        $patterns = $this->patterns;
        if (null !== $patterns) {
            $files = new RecursiveCallbackFilterIterator(
                $files,
                fn (SplFileInfo $file, string $path, RecursiveDirectoryIterator $directory): bool =>
                    !$directory->hasChildren() || !$patterns->excludesDirectory($path)
            );
        }
        $files = new RecursiveIteratorIterator(
            $files,
            RecursiveIteratorIterator::LEAVES_ONLY,
            RecursiveIteratorIterator::CATCH_GET_CHILD
        );

        return $files;
    }
}
