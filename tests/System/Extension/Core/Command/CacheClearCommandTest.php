<?php

namespace Phpactor\Tests\System\Extension\Core\Command;

use Phpactor\Tests\System\SystemTestCase;
use Override;

class CacheClearCommandTest extends SystemTestCase
{
    public function setUp(): void
    {
        $this->workspace()->reset();
        $this->loadProject('Animals');
    }

    public function testCacheClear(): void
    {
        $process = $this->phpactorFromStringArgs('cache:clear');
        $this->assertSuccess($process);
        $this->assertStringContainsString('Cache cleared', $process->getOutput());
    }

    /**
     * Use a different cache directory here so that the cache
     * shared by the other tests is not affected and the tests are
     * as fast as possible.
     */
    #[Override]
    protected function cacheHome(): string
    {
        return $this->workspace()->path('cache');
    }
}
