<?php

namespace App\Documents;

use RuntimeException;

/**
 * A refusal of App\Documents\Counterparties (milestone 22) with its fixed code and the status of the answer, which the
 * controller renders: 422 for the input (ours, taken with the other counterparty in counterpartyId or null when the
 * counterparty holds the identifier itself, last_identifier, same_company, invalid, name, same, merged, max,
 * query_too_short, and not_found for a chosen counterparty the user does not see, exactly like a missing one), 403
 * not_allowed, 404 not_found for a counterparty or an identifier that is not there for the user, 409 counterparties_off
 * and our_company_missing for a document. The message is the code.
 */
class CounterpartyException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, public readonly int $status = 422, public readonly ?int $counterpartyId = null)
    {
        parent::__construct($errorCode);
    }
}
