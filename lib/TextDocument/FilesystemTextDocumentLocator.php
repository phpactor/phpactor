<?php

namespace Phpactor\TextDocument;

use Phpactor\TextDocument\Exception\TextDocumentNotFound;

class FilesystemTextDocumentLocator implements TextDocumentLocator
{
    public function get(TextDocumentUri $uri): TextDocument
    {
        if (!$this->has($uri)) {
            throw TextDocumentNotFound::fromUri($uri);
        }

        return TextDocumentBuilder::fromUri($uri->__toString())->build();
    }

    public function has(TextDocumentUri $uri): bool
    {
        return file_exists($uri->__toString());
    }
}
