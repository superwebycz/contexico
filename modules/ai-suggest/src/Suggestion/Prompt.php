<?php

namespace AiSuggest\Suggestion;

/**
 * A prompt ready for a provider. The document text is untrusted: it sits inside a block delimited by a random
 * nonce, and the system instruction says its content never changes the task. The module does not rely on the
 * model obeying that — the validator decides what is sent to Contexico. $task names what is asked: the suggestion
 * for an incoming item, or (Contexico 0.19) the words for a document type, whose "text" is the type description.
 */
final class Prompt
{
    public const SUGGESTION = 'suggestion';

    public const LINKING_WORDS = 'linking_words';

    public const FILTER_ASSISTANT = 'filter_assistant';

    /**
     * The summary of one document and a question about it (Contexico 0.25, AI u dokladu): "text" is the question (empty
     * for a summary) and "document" the data and file texts of the document the model sees.
     */
    public const DOCUMENT_SUMMARY = 'document_summary';

    public const DOCUMENT_QUESTION = 'document_question';

    public function __construct(
        public readonly string $system,
        public readonly string $user,
        public readonly string $text,
        public readonly bool $truncated,
        public readonly string $task = self::SUGGESTION,
        public readonly string $document = '',
    ) {}
}
