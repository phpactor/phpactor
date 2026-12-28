<?php

namespace Phpactor\Extension\LanguageServer\Cache;

use Amp\Promise;
use Closure;
use Phpactor\LanguageServerProtocol\TextDocumentItem;
use Throwable;

/**
 * Remembers the result of an expensive whole-document computation
 * (e.g. running an external linter) until the document text changes.
 *
 * Only the most recent result per document URI is kept.
 * Concurrent requests for the same text share the same promise.
 * Failed computations are not cached.
 *
 * @template T
 */
final class DocumentResultCache
{
    /**
     * @var array<string,array{string,Promise<T>}>
     */
    private array $entries = [];

    /**
     * @param Closure(): Promise<T> $compute
     * @return Promise<T>
     */
    public function get(TextDocumentItem $textDocument, Closure $compute): Promise
    {
        $uri = $textDocument->uri;
        $hash = hash('xxh128', $textDocument->text);

        if (isset($this->entries[$uri]) && $this->entries[$uri][0] === $hash) {
            return $this->entries[$uri][1];
        }

        $promise = $compute();
        $this->entries[$uri] = [$hash, $promise];

        $promise->onResolve(function (?Throwable $error) use ($uri, $promise): void {
            if ($error === null) {
                return;
            }
            if (isset($this->entries[$uri]) && $this->entries[$uri][1] === $promise) {
                unset($this->entries[$uri]);
            }
        });

        return $promise;
    }
}
