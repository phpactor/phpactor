<?php

namespace Phpactor\Extension\PHPUnit\CodeTransform;

use Generator;
use Phpactor\CodeBuilder\Domain\Builder\SourceCodeBuilder;
use Phpactor\CodeBuilder\Domain\Updater;
use Phpactor\TextDocument\TextDocument;
use Phpactor\TextDocument\TextEdits;
use Phpactor\WorseReflection\Core\ClassName;
use Phpactor\WorseReflection\Core\Reflection\ReflectionClass;
use Phpactor\WorseReflection\Core\Reflection\ReflectionClassLike;
use Phpactor\CodeTransform\Domain\SourceCode;
use Phpactor\WorseReflection\Reflector;
use Webmozart\Assert\Assert;

class GenerateTestMethods
{
    private const TEST_CASE = 'PHPUnit\Framework\TestCase';
    private const METHODS_TO_GENERATE = [
        'setUp',
        'tearDown',
    ];

    public function __construct(
        private Reflector $reflector,
        private Updater $updater,
    ) {
    }

    /** @return Generator<string> */
    public function getGeneratableTestMethods(SourceCode $source): Generator
    {
        $classes = $this->reflector->reflectClassesIn($source);
        if (count($classes->classes()) !== 1) {
            return;
        }

        $class = $classes->classes()->first();
        if (!$class instanceof ReflectionClass) {
            return;
        }

        if (!$class->isInstanceOf(ClassName::fromString(self::TEST_CASE))) {
            return;
        }

        foreach (self::METHODS_TO_GENERATE as $methodName) {
            if ($this->canGenerate($class, $methodName)) {
                yield $methodName;
            }
        }

        return;
    }

    public function generateMethod(TextDocument $document, string $methodName): TextEdits
    {
        Assert::inArray(
            $methodName,
            self::METHODS_TO_GENERATE,
            sprintf('%s can not generate "%s" with class', __CLASS__, $methodName),
        );

        $class = $this->reflector->reflectClassesIn($document)->classes()->first();

        $builder = SourceCodeBuilder::create();
        $builder->namespace($class->name()->namespace());
        $classBuilder = $builder->class($class->name()->short());

        if (!$this->canGenerate($class, $methodName)) {
            return TextEdits::none();
        }

        $classBuilder ->method($methodName) ->visibility('public') ->returnType('void') ;

        return $this->updater->textEditsFor($builder->build(), $document);
    }

    private function canGenerate(ReflectionClassLike $class, string $methodName): bool
    {
        $methods = $class->methods();
        if (!$methods->has($methodName)) {
            return true;
        }

        // Only override PHPUnit's empty hooks, never a custom base class's implementation.
        return (string) $class->name() !== self::TEST_CASE
            && (string) $methods->get($methodName)->declaringClass()->name() === self::TEST_CASE;
    }
}
