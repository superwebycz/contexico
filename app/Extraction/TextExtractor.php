<?php

namespace App\Extraction;

interface TextExtractor
{
    public function supports(string $mimeType): bool;

    /**
     * @throws ExtractionException
     */
    public function extract(string $localPath, string $mimeType): ExtractionResult;
}
