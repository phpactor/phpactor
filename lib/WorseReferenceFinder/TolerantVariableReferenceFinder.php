<?php

namespace Phpactor\WorseReferenceFinder;

use Generator;
use Microsoft\PhpParser\ClassLike;
use Microsoft\PhpParser\FunctionLike;
use Microsoft\PhpParser\MissingToken;
use Microsoft\PhpParser\Node;
use Microsoft\PhpParser\Node\CatchClause;
use Microsoft\PhpParser\Node\Expression\AnonymousFunctionCreationExpression;
use Microsoft\PhpParser\Node\Expression\ArrowFunctionCreationExpression;
use Microsoft\PhpParser\Node\Expression\ScopedPropertyAccessExpression;
use Microsoft\PhpParser\Node\Expression\Variable;
use Microsoft\PhpParser\Node\Parameter;
use Microsoft\PhpParser\Node\PropertyDeclaration;
use Microsoft\PhpParser\Node\SourceFileNode;
use Microsoft\PhpParser\Node\UseVariableName;
use Phpactor\WorseReflection\Core\AstProvider;
use Microsoft\PhpParser\Token;
use Phpactor\ReferenceFinder\PotentialLocation;
use Phpactor\ReferenceFinder\ReferenceFinder;
use Phpactor\TextDocument\ByteOffset;
use Phpactor\TextDocument\Location;
use Phpactor\TextDocument\TextDocument;
use function assert;
use Exception;

class TolerantVariableReferenceFinder implements ReferenceFinder
{
    public function __construct(
        private AstProvider $parser,
        private bool $includeDefinition = false
    ) {
    }

    /**
     * @return Generator<PotentialLocation>
     */
    public function findReferences(TextDocument $document, ByteOffset $byteOffset): Generator
    {
        $sourceNode = $this->parser->get($document);
        $variable = $this->variableNodeFromSource($sourceNode, $byteOffset->toInt());
        if ($variable === null) {
            return false;
        }

        $scopeNode = $this->scopeNode($variable);
        $referencesGenerator = $this->find($scopeNode, $this->variableName($variable), $document->uri());

        if (false === $this->includeDefinition) {
            $referencesGenerator->next();
        }

        if ($referencesGenerator->valid()) {
            yield from $referencesGenerator;
        }

        return true;
    }

    private function variableNodeFromSource(SourceFileNode $sourceNode, int $offset): ?Node
    {
        $node = $sourceNode->getDescendantNodeAtPosition($offset);

        if (
            false === $node instanceof Variable &&
            false === $node instanceof UseVariableName &&
            false === $node instanceof Parameter &&
            false === $node instanceof CatchClause
        ) {
            return null;
        }

        if ($node instanceof Parameter) {
            if ($node->visibilityToken) {
                return null;
            }
        }

        if ($node instanceof Variable && $this->isStaticPropertyName($node)) {
            return null;
        }

        if ($node instanceof Variable && $node->getFirstAncestor(PropertyDeclaration::class)) {
            return null;
        }

        return $node;
    }

    private function scopeNode(Node $variable): Node
    {
        if ($variable instanceof CatchClause) {
            return $variable;
        }

        $name = $this->variableName($variable);

        if (null === $name) {
            return $variable;
        }

        $scopeNode = $variable->getFirstAncestor(FunctionLike::class, ClassLike::class, SourceFileNode::class, CatchClause::class);
        while ($scopeNode && !$this->hasOwnVariable($name, $scopeNode)) {
            $scopeNode = $scopeNode->getFirstAncestor(FunctionLike::class, ClassLike::class, SourceFileNode::class, CatchClause::class);
        }

        if (null === $scopeNode) {
            throw new Exception(
                'Could not determine scope node, this should not happen as ' .
                'there should always be a SourceFileNode.'
            );
        }

        return $scopeNode;
    }

    private function isStaticPropertyName(Variable $variable): bool
    {
        return $variable->parent instanceof ScopedPropertyAccessExpression
            && $variable->parent->scopeResolutionQualifier !== $variable;
    }

    /**
     * Return false if the variable with the given name belongs to the parent
     * scope of the node.
     */
    private function hasOwnVariable(string $name, Node $node): bool
    {
        if ($node instanceof AnonymousFunctionCreationExpression) {
            return !$this->nameExistsInUseClause($name, $node);
        }

        if ($node instanceof ArrowFunctionCreationExpression) {
            /** @phpstan-ignore-next-line [TR] No trust */
            foreach ($node->parameters?->getElements() ?? [] as $parameter) {
                if ($parameter instanceof Parameter && $parameter->getName() === $name) {
                    return true;
                }
            }
            return false;
        }

        if ($node instanceof CatchClause) {
            return $this->variableName($node) === $name;
        }

        return true;
    }

    private function nameExistsInUseClause(string $variableName, AnonymousFunctionCreationExpression $function): bool
    {
        if (
            $function->anonymousFunctionUseClause === null
            || $function->anonymousFunctionUseClause->useVariableNameList === null
            || $function->anonymousFunctionUseClause->useVariableNameList instanceof MissingToken
        ) {
            return false;
        }

        foreach ($function->anonymousFunctionUseClause->useVariableNameList->getElements() as $useVariableName) {
            assert($useVariableName instanceof UseVariableName);
            if ($this->variableName($useVariableName) == $variableName) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return Generator<PotentialLocation>
     */
    private function find(Node $scopeNode, ?string $name, ?string $uri): Generator
    {
        if (null === $uri || null === $name) {
            return;
        }
        if ($scopeNode instanceof CatchClause && $scopeNode->variableName instanceof Token && $name == substr((string)$scopeNode->variableName->getText($scopeNode->getFileContents()), 1)) {
            yield PotentialLocation::surely(
                Location::fromPathAndOffsets($uri, $scopeNode->variableName->start, $scopeNode->variableName->getEndPosition())
            );
        }

        /** @var Node $node */
        foreach ($scopeNode->getChildNodes() as $node) {
            if ($node instanceof FunctionLike && $this->hasOwnVariable($name, $node)) {
                continue;
            }

            if ($node instanceof Variable && $this->isStaticPropertyName($node)) {
                continue;
            }

            if ($node instanceof Variable && $name == (string)$node->getName()) {
                yield PotentialLocation::surely(
                    Location::fromPathAndOffsets($uri, $node->getStartPosition(), $node->getEndPosition())
                );
                continue;
            }

            if ($node instanceof Parameter && $name == $node->getName()) {
                $variableName = $node->variableName;
                if (!$variableName instanceof Token) {
                    continue;
                }
                yield PotentialLocation::surely(
                    Location::fromPathAndOffsets($uri, $variableName->start, $variableName->start + $variableName->length)
                );
                continue;
            }

            if ($node instanceof UseVariableName && $name == $node->getName()) {
                yield PotentialLocation::surely(
                    Location::fromPathAndOffsets($uri, $node->getStartPosition(), $node->getEndPosition())
                );
                continue;
            }

            yield from $this->find($node, $name, $uri);
        }
    }

    private function variableName(Node $variable): ?string
    {
        if (
            $variable instanceof Variable ||
            $variable instanceof UseVariableName ||
            $variable instanceof Parameter
        ) {
            return $variable->getName();
        }

        if ($variable instanceof CatchClause && $variable->variableName) {
            return substr((string)$variable->variableName->getText($variable->getFileContents()), 1);
        }

        return null;
    }
}
