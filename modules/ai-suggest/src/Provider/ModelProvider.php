<?php

namespace AiSuggest\Provider;

use AiSuggest\Suggestion\Prompt;

interface ModelProvider
{
    /**
     * Asks the model for a structured answer following $schema.
     *
     * @param  array<string, mixed>  $schema
     *
     * @throws ProviderException
     */
    public function suggest(Prompt $prompt, array $schema): ProviderResult;

    public function name(): string;

    /**
     * Whether the document text leaves the local network with this provider.
     */
    public function isCloud(): bool;
}
