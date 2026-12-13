<?php

namespace Phpactor\WorseReflection\Tests\Unit\Core;

use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Phpactor\WorseReflection\Core\ClassName;
use Phpactor\WorseReflection\Core\Type;
use Phpactor\WorseReflection\Core\Type\GenericClassType;
use Phpactor\WorseReflection\Core\TypeFactory;
use Phpactor\WorseReflection\ReflectorBuilder;

class TypeTest extends TestCase
{
    #[DataProvider('provideToDeclaration')]
    public function testToDeclaration(Type $type, ?string $expected): void
    {
        self::assertSame($expected, $type->toDeclaration());
    }

    /**
     * @return Generator<string,array{Type,?string}>
     */
    public static function provideToDeclaration(): Generator
    {
        $reflector = ReflectorBuilder::create()->build();

        yield 'scalar' => [TypeFactory::int(), 'int'];
        yield 'literal' => [TypeFactory::intLiteral(12), 'int'];
        yield 'class' => [TypeFactory::class('Foo\Bar'), 'Bar'];
        yield 'generic class' => [new GenericClassType($reflector, ClassName::fromString('Foo\Bar'), [TypeFactory::int()]), 'Bar'];
        yield 'nullable' => [TypeFactory::nullable(TypeFactory::string()), '?string'];
        yield 'nullable generic class' => [TypeFactory::nullable(new GenericClassType($reflector, ClassName::fromString('Foo\Bar'), [TypeFactory::int()])), '?Bar'];
        yield 'union' => [TypeFactory::union(TypeFactory::int(), TypeFactory::string(), TypeFactory::null()), 'int|string|null'];
        yield 'union with different arrays' => [
            TypeFactory::union(TypeFactory::array(TypeFactory::int()), TypeFactory::array(TypeFactory::string())),
            'array',
        ];
        yield 'union with mixed' => [TypeFactory::union(TypeFactory::int(), TypeFactory::mixed()), 'mixed'];
        yield 'union with an unknown type' => [TypeFactory::union(TypeFactory::int(), TypeFactory::unknown()), null];
        yield 'null' => [TypeFactory::null(), null];
        yield 'unknown' => [TypeFactory::unknown(), null];
    }
}
