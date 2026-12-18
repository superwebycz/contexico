<?php

namespace App\Documents;

/**
 * One request of the document assistant as DocumentAssistantText composed it (milestone 25, part A2): the body of
 * POST <base>/document-assistant whose encoded size was measured, whether the module gets everything, how many
 * characters of the document it gets, and the original full text of every attachment that was sent, so that a citation
 * is verified and cut from the original text without reading the document again. Kept only in memory for one request.
 */
final readonly class DocumentAssistantPayload
{
    /**
     * @param  array<string, mixed>  $body  the whole body, exactly as measured
     * @param  int  $bytes  the size of the body encoded with DocumentAssistantText::JSON_FLAGS
     * @param  int  $sentChars  characters of the data block and of the texts in the body
     * @param  string  $data  the data block of the document as sent (citations with file_id null)
     * @param  array<int, array{name: string, text: string}>  $originals  the full text of each sent attachment by its id
     */
    public function __construct(
        public array $body,
        public int $bytes,
        public bool $complete,
        public int $sentChars,
        public string $data,
        private array $originals,
    ) {}

    /**
     * Whether the text of an attachment was sent (the summary needs one).
     */
    public function hasText(): bool
    {
        return $this->originals !== [];
    }

    /**
     * The ids of the attachments whose text was sent, in the order of the body.
     *
     * @return list<int>
     */
    public function fileIds(): array
    {
        return array_keys($this->originals);
    }

    /**
     * The original full text of a sent attachment; null for an attachment whose text was not sent.
     */
    public function original(int $fileId): ?string
    {
        return $this->originals[$fileId]['text'] ?? null;
    }

    /**
     * The name of a sent attachment; null for an attachment whose text was not sent.
     */
    public function fileName(int $fileId): ?string
    {
        return $this->originals[$fileId]['name'] ?? null;
    }
}
