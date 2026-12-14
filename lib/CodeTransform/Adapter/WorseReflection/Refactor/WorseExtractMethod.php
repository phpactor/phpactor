<?php

namespace Phpactor\CodeTransform\Adapter\WorseReflection\Refactor;

use Phpactor\TextDocument\TextDocumentBuilder;
use Phpactor\WorseReflection\Bridge\TolerantParser\AstProvider\TolerantAstProvider;
use Microsoft\PhpParser\FunctionLike;
use Microsoft\PhpParser\Node;
use Microsoft\PhpParser\Node\CatchClause;
use Microsoft\PhpParser\Node\Expression\AnonymousFunctionCreationExpression;
use Microsoft\PhpParser\Node\Expression\ArrowFunctionCreationExpression;
use Microsoft\PhpParser\Node\MethodDeclaration;
use Microsoft\PhpParser\Node\Parameter;
use Microsoft\PhpParser\Node\SourceFileNode;
use Microsoft\PhpParser\Node\Statement\CompoundStatementNode;
use Microsoft\PhpParser\Node\Statement\ReturnStatement;
use Phpactor\CodeTransform\Domain\SourceCode;
use Phpactor\CodeBuilder\Domain\Updater;
use Phpactor\TextDocument\TextDocumentEdits;
use Phpactor\TextDocument\TextDocumentUri;
use Phpactor\TextDocument\TextEdit;
use Phpactor\WorseReflection\Reflector;
use Phpactor\WorseReflection\Core\AstProvider;
use Phpactor\CodeBuilder\Domain\BuilderFactory;
use Microsoft\PhpParser\TokenKind;
use Phpactor\WorseReflection\Core\Inference\Assignments;
use Phpactor\WorseReflection\Core\Inference\Variable;
use Phpactor\CodeTransform\Domain\Refactor\ExtractMethod;
use Phpactor\CodeBuilder\Domain\Builder\SourceCodeBuilder;
use Phpactor\CodeBuilder\Domain\Builder\MethodBuilder;
use Phpactor\CodeTransform\Domain\Exception\TransformException;
use Phpactor\CodeTransform\Domain\Utils\TextUtils;
use Phpactor\WorseReflection\Core\Reflection\ReflectionMethod;
use function iterator_to_array;
use function prev;

class WorseExtractMethod implements ExtractMethod
{
    public function __construct(
        private Reflector $reflector,
        private BuilderFactory $factory,
        private Updater $updater,
        private AstProvider $parser = new TolerantAstProvider(),
    ) {
    }

    public function canExtractMethod(SourceCode $source, int $offsetStart, int $offsetEnd): bool
    {
        if ($offsetEnd == $offsetStart || $offsetEnd - $offsetStart === strlen($source->__toString())) {
            return false;
        }
        $node = $this->parser->get($source);
        $endNode = $node->getDescendantNodeAtPosition($offsetEnd);
        $startNode = $node->getDescendantNodeAtPosition($offsetStart);

        if (!$startNode->getFirstAncestor(MethodDeclaration::class)) {
            return false;
        }

        if (
            $endNode instanceof CompoundStatementNode &&
            $endNode->openBrace->getEndPosition() < $offsetEnd &&
            $endNode->closeBrace->getStartPosition() >= $offsetEnd &&
            count($endNode->statements) > 0
        ) {
            $stmt = end($endNode->statements);

            while ($stmt->getEndPosition() > $offsetEnd) {
                $prev = prev($endNode->statements);
                if ($prev === false) {
                    break;
                }
                $stmt = $prev;
            }

            $endNode = $stmt ?? $endNode;
        }

        while ($endNode->parent && !($endNode->parent instanceof CompoundStatementNode)) {
            $endNode = $endNode->parent;
        }

        if (
            $startNode instanceof CompoundStatementNode &&
            $startNode->openBrace->getEndPosition() <= $offsetStart &&
            $startNode->closeBrace->getStartPosition() > $offsetStart &&
            count($startNode->statements) > 0
        ) {
            $stmt = current($startNode->statements);
            if (!$stmt instanceof Node) {
                return false;
            }
            while ($stmt && $stmt->getStartPosition() < $offsetStart) {
                $stmt = next($startNode->statements);
            }

            $startNode = $stmt ?? $startNode;
            if (!$startNode instanceof Node) {
                return false;
            }
        }

        while ($startNode->parent && !($startNode->parent instanceof CompoundStatementNode)) {
            $startNode = $startNode->parent;
        }

        if ($startNode->parent != $endNode->parent) {
            return false;
        }

        return true;
    }

    public function extractMethod(SourceCode $source, int $offsetStart, int $offsetEnd, string $name): TextDocumentEdits
    {
        if (!$this->canExtractMethod($source, $offsetStart, $offsetEnd)) {
            throw new TransformException('Cannot extract method. Check if start and end statements are in different scopes.');
        }

        $isExpression = $this->isSelectionAnExpression($source, $offsetStart, $offsetEnd);

        $selection = $source->extractSelection($offsetStart, $offsetEnd);
        $builder = $this->factory->fromSource($source);
        $reflectionMethod = $this->reflectMethod($offsetEnd, $source, $name);

        $methodBuilder = $this->createMethodBuilder($reflectionMethod, $builder, $name);
        $newMethodBody = $this->removeIndentation($selection);
        if ($isExpression) {
            $newMethodBody = $this->addExpressionReturn($newMethodBody, $source, $offsetEnd, $methodBuilder);
        }
        $methodBuilder->body()->line($newMethodBody);

        $locals = $this->scopeLocalVariables($source, $offsetStart, $offsetEnd);

        if ($reflectionMethod->isStatic()) {
            $methodBuilder->static();
        }

        $parameterVariables = $this->parameterVariables($locals->lessThan($offsetStart), $selection, $offsetStart);
        $args = $this->addParametersAndGetArgs($parameterVariables, $methodBuilder, $builder);

        $returnVariables = $this->returnVariables($locals, $reflectionMethod, $source, $offsetStart, $offsetEnd);

        $returnAssignment = $this->addReturnAndGetAssignment(
            $returnVariables,
            $methodBuilder,
            $args
        );

        $prototype = $builder->build();

        $replacement = $this->replacement($name, $args, $selection, $returnAssignment, $reflectionMethod->isStatic());

        if ($isExpression) {
            $replacement = rtrim($replacement, ';');
        }

        return new TextDocumentEdits(
            TextDocumentUri::fromString($source->uri()->path()),
            $this->updater->textEditsFor($prototype, $source)
                ->add(TextEdit::create($offsetStart, $offsetEnd - $offsetStart, $replacement))
        );
    }

    /**
     * @return array<string, Variable>
     */
    private function parameterVariables(Assignments $locals, string $selection, int $offsetStart): array
    {
        $variableNames = $this->variableNames($selection);

        $parameterVariables = [];
        foreach ($variableNames as $variable) {
            $variables = $locals->lessThanOrEqualTo($offsetStart)->byName($variable);
            if ($variables->count()) {
                $parameterVariables[$variable] = $variables->last();
            }
        }

        return $parameterVariables;
    }

    /**
     * @return array<string, Variable>
     */
    private function returnVariables(
        Assignments $locals,
        ReflectionMethod $reflectionMethod,
        string $source,
        int $offsetStart,
        int $offsetEnd
    ): array {
        // variables that are:
        //
        // - defined in the selection
        // - and used in the parent scope
        // - after the end offset
        $tailDependencies = $this->variableNames(
            $tail = substr(
                $source,
                $offsetEnd,
                $reflectionMethod->position()->end()->toInt() - $offsetEnd
            )
        );

        $returnVariables = [];
        foreach ($tailDependencies as $variable) {
            $variables = $locals->byName($variable)
                ->assignmentsOnly()
                ->lessThanOrEqualTo($offsetEnd)
                ->greaterThanOrEqualTo($offsetStart);

            if ($variables->count()) {
                $returnVariables[$variable] = $variables->last();
            }
        }

        return $returnVariables;
    }

    private function removeIndentation(string $selection): string
    {
        return TextUtils::removeIndentation($selection);
    }

    private function createMethodBuilder(ReflectionMethod $reflectionMethod, SourceCodeBuilder $builder, string $name): MethodBuilder
    {
        $classLikeBuilder = $builder->classLike($reflectionMethod->class()->name()->short());

        return $classLikeBuilder->method($name)->visibility('private');
    }

    private function reflectMethod(int $offsetEnd, SourceCode $source, string $name): ReflectionMethod
    {
        $offset = $this->reflector->reflectOffset($source, $offsetEnd);
        $thisVariable = $offset->frame()->locals()->byName('this');

        if ($thisVariable->count() === 0) {
            throw new TransformException('Cannot extract method, not in class scope');
        }

        $type = $thisVariable->last()->type()->expandTypes()->classLike()->firstOrNull();

        if (!$type) {
            throw new TransformException('Cannot extract method, not in class scope');
        }
        $className = $type->name();

        $reflectionClass = $this->reflector->reflectClassLike((string) $className);

        $methods = $reflectionClass->methods();
        if ($methods->belongingTo($className)->has($name)) {
            throw new TransformException(sprintf('Class "%s" already has method "%s"', (string) $className, $name));
        }

        // returns the method that the offset is within
        $member = $methods->belongingTo($className)->atOffset($offsetEnd)->first();

        if (!$member instanceof ReflectionMethod) {
            throw new TransformException(sprintf('Member should have been a method but it was a "%s"', get_class($member)));
        }

        return $member;
    }
    /**
     * @param array<string, Variable> $freeVariables
     *
     * @return list<string>
     */
    private function addParametersAndGetArgs(array $freeVariables, MethodBuilder $methodBuilder, SourceCodeBuilder $builder): array
    {
        $args = [];

        foreach ($freeVariables as $freeVariable) {
            if (in_array($freeVariable->name(), [ 'this', 'self' ])) {
                continue;
            }

            $parameterBuilder = $methodBuilder->parameter($freeVariable->name());
            $variableType = $freeVariable->type();
            if ($declaration = $variableType->toDeclaration()) {
                $parameterBuilder->type($declaration);
                foreach ($variableType->expandTypes()->classLike() as $classType) {
                    $builder->use($classType->toPhpString());
                }
            }

            $args[] = '$' . $freeVariable->name();
        }

        return $args;
    }

    /**
     * @return Assignments<Variable>
     */
    private function scopeLocalVariables(SourceCode $source, int $offsetStart, int $offsetEnd): Assignments
    {
        return $this->reflector->reflectOffset(
            $source,
            $offsetEnd
        )->frame()->locals();
    }

    /**
     * @return list<string>
     */
    private function variableNames(string $source): array
    {
        $node = $this->parseSelection($source);
        return $this->extractVariableNamesFromNode($node, []);
    }

    /**
     * @param list<string> $ignoreNames
     * @return list<string>
     */
    private function extractVariableNamesFromNode(Node $node, array $ignoreNames): array
    {
        $fileContents = $node->getFileContents();

        if ($node instanceof AnonymousFunctionCreationExpression) {
            $useClause = $node->anonymousFunctionUseClause;
            return $useClause ? $this->extractVariableNamesFromNode($useClause, $ignoreNames) : [];
        }

        if ($node instanceof ArrowFunctionCreationExpression) {
            /** @phpstan-ignore-next-line [TR] No trust */
            foreach ($node->parameters?->getChildNodes() ?? [] as $parameter) {
                if ($parameter instanceof Parameter) {
                    $ignoreNames[] = (string) $parameter->variableName->getText($fileContents);
                }
            }

            $expression = $node->resultExpression;
            return $expression instanceof Node ? $this->extractVariableNamesFromNode($expression, $ignoreNames) : [];
        }

        if ($node instanceof FunctionLike) {
            return [];
        }

        if ($node instanceof CatchClause && $node->variableName !== null) {
            $ignoreNames[] = (string) $node->variableName->getText($fileContents);
        }
        $variables = [];
        foreach ($node->getChildNodesAndTokens() as $nodeOrToken) {
            if ($nodeOrToken instanceof Node) {
                $variables = array_merge($variables, $this->extractVariableNamesFromNode($nodeOrToken, $ignoreNames));
                continue;
            }

            if ($nodeOrToken->kind == TokenKind::VariableName) {
                $text = $nodeOrToken->getText($fileContents);
                if (is_string($text) && !in_array($text, $ignoreNames, true)) {
                    $variables[] = substr($text, 1);
                }
            }
        }
        return $variables;
    }

    /**
     * @param array<string, Variable> $returnVariables
     * @param list<string> $args
     */
    private function addReturnAndGetAssignment(array $returnVariables, MethodBuilder $methodBuilder, array $args): ?string
    {
        $returnVariables = array_filter($returnVariables, function (Variable $variable) {
            return false === in_array($variable->name(), ['self', 'this']);
        });

        $returnVariables = array_filter($returnVariables, function (Variable $variable) use ($args) {
            if ($variable->type()->isPrimitive()) {
                return true;
            }

            return false === in_array('$' . $variable->name(), $args);
        });

        if ($returnVariables === []) {
            return null;
        }

        if (count($returnVariables) === 1) {
            /** @var Variable $variable */
            $variable = reset($returnVariables);
            $methodBuilder->body()->line('return $' . $variable->name() . ';');
            $type = $variable->type()->generalize()->reduce();
            if ($declaration = $type->toDeclaration()) {
                $methodBuilder->returnType($declaration, $type);
                foreach ($type->expandTypes()->classLike() as $classType) {
                    $methodBuilder->end()->end()->use($classType->name()->full());
                }
            }

            return '$' . $variable->name();
        }

        $names = implode(', ', array_map(function (Variable $variable) {
            return '$' . $variable->name();
        }, $returnVariables));

        $methodBuilder->body()->line('return [' . $names . '];');
        $methodBuilder->returnType('array');

        return 'list(' . $names . ')';
    }

    /**
     * @param list<string> $args
     */
    private function replacement(string $name, array $args, string $selection, ?string $returnAssignment, bool $isStatic): string
    {
        $indentation = str_repeat(' ', TextUtils::stringIndentation($selection));
        $callString = ($isStatic ? 'self::' : '$this->') . $name . '(' . implode(', ', $args) . ');';

        if (empty($returnAssignment)) {
            $replacement = $indentation . $callString;
            $selectionRootNode = $this->parseSelection($selection);

            if ($this->nodeContainsReturnStatement($selectionRootNode)) {
                $replacement = 'return ' . $replacement;
            }

            return $replacement;
        }

        return $indentation . $returnAssignment . ' = ' . $callString;
    }

    private function nodeContainsReturnStatement(Node $node): bool
    {
        foreach ($node->getDescendantNodes(
            function (Node $n) {
                return !($n instanceof FunctionLike);
            }
        ) as $node) {
            if ($node instanceof ReturnStatement) {
                return true;
            }
        }
        return false;
    }

    private function isSelectionAnExpression(SourceCode $source, int $offsetStart, int $offsetEnd): bool
    {
        $node = $this->parser->get($source);
        $endNode = $node->getDescendantNodeAtPosition($offsetEnd);

        // end node is in the statement body, get last child node
        if ($endNode instanceof CompoundStatementNode) {
            $childNodes = iterator_to_array($endNode->getChildNodes());
            $endNode = end($childNodes);
            assert($endNode instanceof Node);
        }

        // get the positional parent of the node
        while ($endNode->parent && $endNode->getEndPosition() === $endNode->parent->getEndPosition()) {
            $endNode = $endNode->parent;
        }

        return !$endNode->parent instanceof CompoundStatementNode;
    }

    private function addExpressionReturn(string $newMethodBody, SourceCode $source, int $offsetEnd, MethodBuilder $methodBuilder): string
    {
        $newMethodBody = 'return ' . $newMethodBody .';';
        $offset = $this->reflector->reflectOffset($source, $offsetEnd);
        $expressionType = $offset->nodeContext()->type();

        if ($declaration = $expressionType->toDeclaration()) {
            $methodBuilder->returnType($declaration, $expressionType);
        }

        foreach ($expressionType->expandTypes()->classLike() as $classType) {
            $methodBuilder->end()->end()->use($classType->name()->full());
        }

        return $newMethodBody;
    }

    private function parseSelection(string $source): SourceFileNode
    {
        $source = '<?php ' . $source;
        $node = $this->parser->get(TextDocumentBuilder::create($source)->build());
        return $node;
    }
}
