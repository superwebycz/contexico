<?php

namespace App\Documents;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * A refusal of a bulk change of documents (milestone 31, T13) with its fixed code and the status of the answer: 422
 * for the content of the selection and of the value (criteria_unknown, criteria_empty, text_not_allowed, too_many with
 * count and limit, department_inactive, field_type_needed, field_unknown, partner_not_found, ours), 409 for the state
 * (our_company_missing and the codes of starting, stopping and undoing a change). It renders itself in the shape of the
 * errors of the web API, {message, error: {code, message, …details}}, in the language of the user; a 422 names the
 * part of the request it refuses under errors as a validation error does. The details are ids and numbers only, with
 * one exception: an administrator learns the name of the author of the change that runs (batch_running). A code may
 * have more than one text (batch_running with or without the progress of the running change).
 */
final class DocumentBatchException extends RuntimeException
{
    /**
     * The texts with a plural form, by the detail whose number chooses it (the limit an administrator sets from 1 to
     * DocumentBatchSettings::MAX_LIMIT).
     */
    private const PLURAL_BY = ['too_many' => 'limit'];

    /**
     * @param  string  $errorCode  the code of dms.document_batches.errors
     * @param  int  $status  422 or 409
     * @param  array<string, int|string>  $details  the extra keys of the error (count, limit), also the placeholders of its text
     * @param  string|null  $field  the part of the request a 422 refuses (selection, value)
     * @param  string|null  $text  the key of the text in dms.document_batches.errors when it is not the code
     */
    public function __construct(public readonly string $errorCode, public readonly int $status = 422, public readonly array $details = [], public readonly ?string $field = null, public readonly ?string $text = null)
    {
        parent::__construct($errorCode);
    }

    /**
     * The answer of the web API.
     */
    public function render(): JsonResponse
    {
        $text = $this->text ?? $this->errorCode;
        $number = $this->details[self::PLURAL_BY[$text] ?? ''] ?? null;
        $message = is_int($number) ? trans_choice('dms.document_batches.errors.'.$text, $number, $this->details) : __('dms.document_batches.errors.'.$text, $this->details);
        $body = ['message' => $message, 'error' => ['code' => $this->errorCode, 'message' => $message, ...$this->details]];
        if ($this->status === 422 && $this->field !== null) {
            $body['errors'] = [$this->field => [$message]];
        }

        return response()->json($body, $this->status);
    }
}
