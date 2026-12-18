<?php

namespace App\Documents;

/**
 * What a manual choice of the business partners of one document or the restoring of its automatic ones did (milestone
 * 31, T3): whether its rows changed, its source and counterparties before (read by Counterparties under the lock of the
 * document, never beforehand), its counterparties after and the audit event written. The bulk change keeps the state
 * before to undo the change; Counterparties::choose() and restore() still answer only the counterparties and their
 * count. Only ids and a source, never a name.
 */
final class CounterpartyChange
{
    /**
     * @param  bool  $changed  whether the rows of the document changed (an audit event was written)
     * @param  string|null  $previousSource  manual, auto, or null without a counterparty, before the action
     * @param  list<int>  $previousIds  the counterparties of the document before the action, sorted
     * @param  list<int>  $ids  the counterparties of the document after the action, sorted
     * @param  int|null  $auditEventId  the audit event of the change, null without a change
     */
    public function __construct(
        public readonly bool $changed,
        public readonly ?string $previousSource,
        public readonly array $previousIds,
        public readonly array $ids,
        public readonly ?int $auditEventId,
    ) {}
}
