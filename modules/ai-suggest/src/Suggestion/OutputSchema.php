<?php

namespace AiSuggest\Suggestion;

/**
 * The JSON schema every provider asks the model to follow. "No value" is an empty string rather than null:
 * not every structured-output implementation supports type unions. "references" is asked for only when the
 * catalogue has link targets (Contexico 0.18), "relations" only when it has them and the administrator switched
 * Návrhy souvislostí on (Contexico 0.19).
 */
final class OutputSchema
{
    public const CONFIDENCE = ['high', 'medium', 'low'];

    /**
     * @return array<string, mixed>
     */
    public static function schema(bool $references = false, bool $relations = false): array
    {
        $schema = [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['document_type_code', 'department', 'fields', 'overall_confidence', 'reason', 'summary'],
            'properties' => [
                'document_type_code' => ['type' => 'string', 'description' => 'Code of one document type from the catalogue, or an empty string when none fits.'],
                'department' => ['type' => 'string', 'description' => 'Name of one department from the catalogue, or an empty string.'],
                'fields' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['key', 'value', 'evidence', 'confidence'],
                        'properties' => [
                            'key' => ['type' => 'string'],
                            'value' => ['type' => 'string'],
                            'evidence' => ['type' => 'string', 'description' => 'Exact quote from the document text the value comes from.'],
                            'confidence' => ['type' => 'string', 'enum' => self::CONFIDENCE],
                        ],
                    ],
                ],
                'overall_confidence' => ['type' => 'string', 'enum' => self::CONFIDENCE],
                'reason' => ['type' => 'string', 'description' => 'One sentence in Czech, at most 200 characters.'],
                'summary' => ['type' => 'string', 'description' => '2 to 4 sentences in the language of the document (Czech when unsure), at most 600 characters; the first sentence names the subject of the document. Only what the text says, or an empty string.'],
            ],
        ];
        if (! $references) {
            return $schema;
        }
        $schema['required'][] = 'references';
        $schema['properties']['references'] = [
            'type' => 'array',
            'description' => 'Numbers of other documents this document refers to (an order, a contract, the original invoice), never its own number. Empty when there are none.',
            'items' => [
                'type' => 'object',
                'additionalProperties' => false,
                'required' => ['type_code', 'number', 'evidence'],
                'properties' => [
                    'type_code' => ['type' => 'string', 'description' => 'One of the "link_targets" codes of the chosen document type.'],
                    'number' => ['type' => 'string', 'description' => 'The number exactly as written in the document.'],
                    'evidence' => ['type' => 'string', 'description' => 'Exact quote from the document text that contains the number.'],
                ],
            ],
        ];
        if ($relations) {
            $schema['required'][] = 'relations';
            $schema['properties']['relations'] = [
                'type' => 'array',
                'description' => 'Other documents the text mentions without their number (e.g. a framework contract by its date), at most 5. Empty when there are none.',
                'items' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['type_code', 'quote'],
                    'properties' => [
                        'type_code' => ['type' => 'string', 'description' => 'One of the "link_targets" codes of the chosen document type.'],
                        'quote' => ['type' => 'string', 'description' => 'Exact quote from the document text that names the other document (its date or subject).'],
                    ],
                ],
            ];
        }

        return $schema;
    }
}
