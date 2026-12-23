<?php

namespace Phpactor\Filesystem\Tests\Adapter\Simple;

use Generator;
use Phpactor\Filesystem\Adapter\Simple\SimpleFileListProvider;
use Phpactor\Filesystem\Domain\FilePath;
use Phpactor\Filesystem\Domain\PathPatterns;
use Phpactor\Filesystem\Tests\Adapter\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Filesystem\Filesystem;

class SimpleFileListProviderTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        $this->initWorkspace();
    }

    /**
     * @param array<string> $includePatterns
     * @param array<string> $excludePatterns
     * @param array<string> $expected
     */
    #[DataProvider('providePatterns')]
    public function testDoesNotDescendIntoExcludedDirectories(
        array $includePatterns,
        array $excludePatterns,
        array $expected
    ): void {
        $root = $this->workspacePath();
        $filesystem = new Filesystem();
        foreach (['src/Foo.php', 'app/var/cache/Bar.php', 'var/cache/dev/Baz.php', 'var/log/dev.log'] as $path) {
            $filesystem->dumpFile($root . '/' . $path, '');
        }
        $absolute = fn (string $path): string => $root . $path;

        $provider = new SimpleFileListProvider(FilePath::fromString($root), false, new PathPatterns(
            array_map($absolute, $includePatterns),
            array_map($absolute, $excludePatterns),
        ));
        $paths = [];
        foreach ($provider->fileList() as $path) {
            $paths[] = substr($path->path(), strlen($root));
        }
        sort($paths);

        self::assertEquals($expected, $paths);
    }

    /**
     * @return Generator<string,array{array<string>,array<string>,array<string>}>
     */
    public static function providePatterns(): Generator
    {
        yield 'no excludes' => [
            ['/**/*.php'],
            [],
            ['/app/var/cache/Bar.php', '/src/Foo.php', '/var/cache/dev/Baz.php', '/var/log/dev.log'],
        ];
        yield 'directory at any depth' => [
            ['/**/*.php'],
            ['/**/var/cache/**/*'],
            ['/src/Foo.php', '/var/log/dev.log'],
        ];
        yield 'files of a directory, but not of its subdirectories' => [
            ['/**/*.php'],
            ['/var/cache/*'],
            ['/app/var/cache/Bar.php', '/src/Foo.php', '/var/cache/dev/Baz.php', '/var/log/dev.log'],
        ];
        yield 'more specific include below the excluded directory' => [
            ['/**/*.php', '/var/cache/dev/**/*'],
            ['/var/**/*'],
            ['/app/var/cache/Bar.php', '/src/Foo.php', '/var/cache/dev/Baz.php', '/var/log/dev.log'],
        ];
    }
}
