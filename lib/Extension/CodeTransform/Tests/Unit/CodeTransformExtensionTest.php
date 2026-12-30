<?php

namespace Phpactor\Extension\CodeTransform\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use Generator;
use PHPUnit\Framework\TestCase;
use Phpactor\CodeBuilder\Adapter\WorseReflection\TypeRenderer\WorseTypeRenderer;
use Phpactor\CodeBuilder\Adapter\WorseReflection\TypeRenderer\WorseTypeRenderer80;
use Phpactor\CodeBuilder\Adapter\WorseReflection\TypeRenderer\WorseTypeRenderer81;
use Phpactor\CodeBuilder\Adapter\WorseReflection\TypeRenderer\WorseTypeRenderer82;
use Phpactor\CodeTransform\Adapter\Native\GenerateNew\ClassGenerator;
use Phpactor\CodeTransform\Domain\ClassName;
use Phpactor\Container\Container;
use Phpactor\Container\PhpactorContainer;
use Phpactor\Extension\ClassToFile\ClassToFileExtension;
use Phpactor\Extension\CodeTransform\CodeTransformExtension;
use Phpactor\Extension\ComposerAutoloader\ComposerAutoloaderExtension;
use Phpactor\Extension\Logger\LoggingExtension;
use Phpactor\Extension\Php\PhpExtension;
use Phpactor\Extension\WorseReflection\WorseReflectionExtension;
use Phpactor\Extension\FilePathResolver\FilePathResolverExtension;

class CodeTransformExtensionTest extends TestCase
{
    public function testLoadServices(): void
    {
        $container = $this->createContainer();

        foreach ($container->getServiceIds() as $serviceId) {
            $service = $container->get($serviceId);
        }
        $this->addToAssertionCount(1);
    }

    #[DataProvider('provideClassNew')]
    public function testClassNew(string $variant): void
    {
        /** @var array<string,ClassGenerator> */
        $generators = $this->createContainer()->get('code_transform_extra.class_generator.variants');
        self::assertArrayHasKey($variant, $generators);
        $generators[$variant]->generateNew(ClassName::fromString('Foo'));
    }

    /**
     * @return Generator<mixed>
     */
    public static function provideClassNew(): Generator
    {
        yield ['default'];
        yield ['interface'];
        yield ['enum'];
        yield ['trait'];
    }

    public function testPhp8TypeRenderer(): void
    {
        foreach ([
            '8.0' => WorseTypeRenderer80::class,
            '8.1' => WorseTypeRenderer81::class,
            '8.2' => WorseTypeRenderer82::class,
            '8.4' => WorseTypeRenderer82::class,
            '8.5.1' => WorseTypeRenderer82::class,
        ] as $version => $renderer) {
            self::assertSame($renderer, $this->createContainer($version)->get(WorseTypeRenderer::class)::class);
        }
    }

    private function createContainer(?string $phpVersion = null): Container
    {
        $container = PhpactorContainer::fromExtensions([
            CodeTransformExtension::class,
            ClassToFileExtension::class,
            ComposerAutoloaderExtension::class,
            FilePathResolverExtension::class,
            LoggingExtension::class,
            PhpExtension::class,
            WorseReflectionExtension::class,
        ], [
            CodeTransformExtension::PARAM_TEMPLATE_PATHS => [
                __DIR__ . '/../../../../../templates/code',
            ],
            FilePathResolverExtension::PARAM_APPLICATION_ROOT => __DIR__,
            PhpExtension::PARAM_VERSION => $phpVersion,
        ]);

        return $container;
    }
}
