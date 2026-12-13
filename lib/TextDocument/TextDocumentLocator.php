<?php

namespace Phpactor\TextDocument;

use Phpactor\TextDocument\Exception\TextDocumentNotFound;

interface TextDocumentLocator
{
    /**
     * Retrieve text document by URI
     *
     * @throws TextDocumentNotFound
     */
    public function get(TextDocumentUri $uri): TextDocument;

    /**
     * Check if the text document exists, without necessarily loading it
     */
    public function has(TextDocumentUri $uri): bool;
}
