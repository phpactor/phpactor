<?php

namespace Phpactor\Extension\LanguageServer\Tests\Unit\Cache;

use Amp\Failure;
use Amp\Success;
use Phpactor\Extension\LanguageServer\Cache\DocumentResultCache;
use Phpactor\LanguageServerProtocol\TextDocumentItem;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use function Amp\Promise\wait;

class DocumentResultCacheTest extends TestCase
{
    public function testReusesResultWhileTextIsUnchanged(): void
    {
        /** @var DocumentResultCache<int> $cache */
        $cache = new DocumentResultCache();
        $calls = 0;
        $compute = function () use (&$calls) {
            return new Success(++$calls);
        };

        $doc = new TextDocumentItem('file:///a.php', 'php', 1, '<?php echo 1;');
        self::assertSame(1, wait($cache->get($doc, $compute)));
        self::assertSame(1, wait($cache->get($doc, $compute)));

        $changed = new TextDocumentItem('file:///a.php', 'php', 2, '<?php echo 2;');
        self::assertSame(2, wait($cache->get($changed, $compute)));

        $other = new TextDocumentItem('file:///b.php', 'php', 1, '<?php echo 2;');
        self::assertSame(3, wait($cache->get($other, $compute)));
        self::assertSame(2, wait($cache->get($changed, $compute)));
    }

    public function testDoesNotCacheFailures(): void
    {
        /** @var DocumentResultCache<string> $cache */
        $cache = new DocumentResultCache();
        $doc = new TextDocumentItem('file:///a.php', 'php', 1, '<?php');

        /** @var Failure<string> $failure */
        $failure = new Failure(new RuntimeException('boom'));

        try {
            wait($cache->get($doc, fn () => $failure));
            self::fail('Exception expected');
        } catch (RuntimeException) {
        }

        self::assertSame('ok', wait($cache->get($doc, fn () => new Success('ok'))));
    }
}
