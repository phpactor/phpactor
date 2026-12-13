<?php

namespace Phpactor\Tests\System;

use Phpactor\Tests\IntegrationTestCase;
use Symfony\Component\Process\Process;

abstract class SystemTestCase extends IntegrationTestCase
{
    protected function phpactorFromStringArgs(string $args, ?string $stdin = null): Process
    {
        chdir($this->workspaceDir());

        $bin = __DIR__ . '/../../bin/phpactor --no-ansi --verbose ';
        $process = Process::fromShellCommandline(sprintf(
            '%s %s %s',
            PHP_BINARY,
            $bin,
            $args
        ), null, [
            'XDG_CACHE_HOME' => $this->cacheHome(),
            'XDG_DATA_HOME' => $this->workspace()->path(),
            'PHPACTOR_UNCONDITIONAL_TRUST' => true,
        ]);

        if ($stdin) {
            $process->setInput($stdin);
        }

        $process->run();

        return $process;
    }

    /**
     * The cache is shared between tests by default to avoid expensive
     * rebuilds, e.g. of the PHP stub map.
     */
    protected function cacheHome(): string
    {
        return __DIR__ . '/../Assets/Cache';
    }
}
