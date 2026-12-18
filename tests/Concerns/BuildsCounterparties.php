<?php

namespace Tests\Concerns;

use App\Documents\Counterparties;
use App\Models\Counterparty;
use App\Models\CounterpartyIdentifier;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentCounterparty;
use App\Models\DocumentType;
use App\Models\Role;
use App\Models\User;
use App\Settings\AppSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Types with the switch Protistrany, documents, identifiers written as "company 12345678" and the counterparties of
 * App\Documents\Counterparties for the tests of milestone 22, part A2 (service level: the identifiers are handed over
 * as DocumentLinks will hand them, nothing is read from a text).
 */
trait BuildsCounterparties
{
    protected function counterparties(): Counterparties
    {
        return app(Counterparties::class);
    }

    protected function ours(string $ico = '87654321', ?string $dic = 'CZ87654321'): void
    {
        app(AppSettings::class)->set(Request::create('/'), null, AppSettings::OUR_COMPANY, [['ico' => $ico, 'dic' => $dic]]);
    }

    protected function noOurs(): void
    {
        app(AppSettings::class)->set(Request::create('/'), null, AppSettings::OUR_COMPANY, []);
    }

    protected function partyType(string $name, bool $switch = true): DocumentType
    {
        return DocumentType::factory()->create(['name' => $name, 'counterparties' => $switch]);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    protected function partyDocument(DocumentType $type, User $owner, string $name = 'Doklad', array $metadata = []): Document
    {
        return Document::factory()->ownedBy($owner)->create([
            'document_type_id' => $type->id,
            'type_version' => $type->version,
            'department_id' => Department::query()->value('id') ?? Department::factory()->create()->id,
            'name' => $name,
            'metadata' => $metadata,
        ]);
    }

    /**
     * A user whose role sees only the given types (all documents of them).
     */
    protected function userOfTypes(DocumentType ...$types): User
    {
        $role = Role::query()->create(['name' => 'Jen '.implode(', ', array_map(fn (DocumentType $type) => (string) $type->getAttribute('name'), $types)), 'name_key' => 'jen '.uniqid(), 'all_types' => false, 'sees_all_documents' => true]);
        $role->documentTypes()->sync(array_map(fn (DocumentType $type) => $type->id, $types));

        return User::factory()->create(['role_id' => $role->id]);
    }

    /**
     * @return array{kind: string, value: string}
     */
    protected static function identifier(string $written): array
    {
        [$kind, $value] = explode(' ', $written, 2);

        return ['kind' => $kind, 'value' => $value];
    }

    /**
     * @return list<array{kind: string, value: string}>
     */
    protected static function party(string ...$written): array
    {
        return array_values(array_map(fn (string $one) => self::identifier($one), $written));
    }

    /**
     * The counterparty holding the identifier, or null.
     */
    protected function holder(string $written): ?int
    {
        $identifier = self::identifier($written);
        $id = CounterpartyIdentifier::query()->where('kind', $identifier['kind'])->where('value', $identifier['value'])->value('counterparty_id');

        return $id === null ? null : (int) $id;
    }

    /**
     * The identifiers of a counterparty as "kind value", sorted.
     *
     * @return list<string>
     */
    protected function identifiersOf(int $counterpartyId): array
    {
        $identifiers = array_values(array_map(fn (CounterpartyIdentifier $identifier) => $identifier->kind.' '.$identifier->value, CounterpartyIdentifier::query()->where('counterparty_id', $counterpartyId)->get()->all()));
        sort($identifiers);

        return $identifiers;
    }

    /**
     * The rows of a document: counterparty id => source, by counterparty id.
     *
     * @return array<int, string>
     */
    protected function rowsOf(Document $document): array
    {
        $rows = [];
        foreach (DocumentCounterparty::query()->where('document_id', $document->id)->orderBy('counterparty_id')->get() as $row) {
            $rows[$row->counterparty_id] = $row->source;
        }

        return $rows;
    }

    /**
     * The documents of a counterparty (any source), sorted.
     *
     * @return list<int>
     */
    protected function documentsOf(int $counterpartyId): array
    {
        return array_values(array_map('intval', DocumentCounterparty::query()->where('counterparty_id', $counterpartyId)->orderBy('document_id')->pluck('document_id')->all()));
    }

    /**
     * A counterparty made the way the synchronization makes it, from one document of the type.
     */
    protected function counterpartyOn(Document $document, string ...$written): int
    {
        $this->counterparties()->sync([$document->id => self::party(...$written)]);

        return (int) $this->holder($written[0]);
    }

    protected function requestBy(?User $user): Request
    {
        $request = Request::create('/');
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    /**
     * Every write statement run by the action.
     *
     * @return list<string>
     */
    protected function writesOf(callable $action): array
    {
        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql) === 1) {
                $writes[] = $query->sql;
            }
        });
        $action();

        return $writes;
    }

    protected function unmerged(): int
    {
        return Counterparty::query()->whereNull('merged_into_id')->count();
    }
}
