<?php

namespace Phpactor\Extension\Configuration\Tests\Unit\Model;

use PHPUnit\Framework\TestCase;
use Phpactor\Container\ContainerBuilder;
use Phpactor\Container\Extension;
use Phpactor\Extension\Configuration\Model\JsonSchemaBuilder;
use Phpactor\MapResolver\Resolver;

class JsonSchemaBuilderTest extends TestCase
{
    public function testBuild(): void
    {
        $extensions = [];
        $extensions[] = get_class($this->createExtension1());

        $schema = (new JsonSchemaBuilder('test', $extensions))->dump();
        self::assertEquals(<<<'EOT'
            {
                "$schema": "https:\/\/json-schema.org\/draft-07\/schema",
                "title": "test",
                "type": "object",
                "properties": {
                    "$schema": {
                        "description": "JSON schema location",
                        "type": [
                            "string",
                            "null"
                        ]
                    },
                    "bar.foo": {
                        "description": "This does something",
                        "type": [
                            "string"
                        ],
                        "default": 1234,
                        "enum": [
                            "one",
                            "two"
                        ]
                    },
                    "foo.bar": {
                        "description": null,
                        "type": [
                            "string"
                        ],
                        "default": "bar"
                    },
                    "bloob": {
                        "description": "Testing boolean defaults",
                        "type": [
                            "boolean"
                        ],
                        "default": false
                    },
                    "patterns": {
                        "description": "Patterns to exclude",
                        "type": [
                            "array",
                            "object"
                        ],
                        "default": [
                            "tests"
                        ]
                    }
                }
            }
            EOT
            , $schema);
    }

    private function createExtension1(): Extension
    {
        return new class() implements Extension {
            public function configure(Resolver $resolver): void
            {
                $resolver->setDefaults([
                    'bar.foo' => 1234,
                    'foo.bar' => 'bar',
                    'bloob' => false,
                    'patterns' => ['tests']
                ]);
                $resolver->setRequired([
                    'bar.foo',
                ]);
                $resolver->setTypes([
                    'bar.foo' => 'string',
                    'foo.bar' => 'string',
                    'bloob' => 'bool',
                    'patterns' => 'array'
                ]);
                $resolver->setDescriptions([
                    'bar.foo' => 'This does something',
                    'bloob' => 'Testing boolean defaults',
                    'patterns' => 'Patterns to exclude'
                ]);
                $resolver->setEnums([
                    'bar.foo' => ['one', 'two'],
                ]);
            }

            public function load(ContainerBuilder $builder): void
            {
            }
        };
    }
}
