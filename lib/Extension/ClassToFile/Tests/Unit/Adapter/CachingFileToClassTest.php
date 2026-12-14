<?php

namespace Phpactor\Extension\ClassToFile\Tests\Unit\Adapter;

use Phpactor\ClassFileConverter\Domain\ClassName;
use Phpactor\ClassFileConverter\Domain\ClassNameCandidates;
use Phpactor\ClassFileConverter\Domain\FilePath;
use Phpactor\ClassFileConverter\Domain\FileToClass;
use Phpactor\Extension\ClassToFile\Adapter\CachingFileToClass;
use PHPUnit\Framework\TestCase;

class CachingFileToClassTest extends TestCase
{
    public function testCachesPerPath(): void
    {
        $inner = new class() implements FileToClass {
            public int $calls = 0;

            public function fileToClassCandidates(FilePath $filePath): ClassNameCandidates
            {
                $this->calls++;
                /** @var ClassNameCandidates $candidates */
                $candidates = ClassNameCandidates::fromClassNames([
                    ClassName::fromString('Foo\\' . basename((string) $filePath, '.php')),
                ]);
                return $candidates;
            }
        };
        $cache = new CachingFileToClass($inner, 2);

        $a = FilePath::fromString('/src/A.php');
        $b = FilePath::fromString('/src/B.php');
        $c = FilePath::fromString('/src/C.php');

        self::assertSame('Foo\\A', (string) $cache->fileToClassCandidates($a)->best());
        self::assertSame('Foo\\A', (string) $cache->fileToClassCandidates($a)->best());
        self::assertSame(1, $inner->calls);

        self::assertSame('Foo\\B', (string) $cache->fileToClassCandidates($b)->best());
        self::assertSame(2, $inner->calls);

        // evicts the oldest entry (A)
        $cache->fileToClassCandidates($c);
        $cache->fileToClassCandidates($b);
        self::assertSame(3, $inner->calls);
        $cache->fileToClassCandidates($a);
        self::assertSame(4, $inner->calls);
    }
}
