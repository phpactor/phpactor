<?php

namespace Phpactor\CodeBuilder\Tests\Unit\Adapter\WorseReflection\TypeRenderer;

use Generator;
use Phpactor\CodeBuilder\Adapter\WorseReflection\TypeRenderer\WorseTypeRenderer;
use Phpactor\CodeBuilder\Adapter\WorseReflection\TypeRenderer\WorseTypeRenderer80;
use Phpactor\WorseReflection\Core\Type\StaticType;

class WorseTypeRenderer80Test extends TypeRendererTestCase
{
    public static function provideType(): Generator
    {
        yield [new StaticType(), 'static'];
    }

    protected function createRenderer(): WorseTypeRenderer
    {
        return new WorseTypeRenderer80();
    }
}
