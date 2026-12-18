<?php

namespace App\Documents;

use App\Models\DocumentFilter;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The personal filters of the Dokumenty list ("Moje filtry", milestone 26) and the only writer of DocumentFilter. A
 * filter keeps a name unique for its owner regardless of case and diacritics, the criteria as
 * DocumentListCriteria::forStoring() gives them (it owns every rule of the criteria and their problems; a filter with
 * a problem is not stored) and the sort of a searched text. The writes of one owner wait for each other on the lock of
 * the owner's row in users: the count against LIMIT, the name and the write; the unique index of the name answers
 * like a taken name. Personal filters are not audited (like the language of a user) and the library reads no document.
 */
final class DocumentFilterLibrary
{
    /**
     * The most filters of one user (fixed, refinement 6).
     */
    public const LIMIT = 30;

    /**
     * The longest name, after trimming and collapsing spaces.
     */
    public const MAX_NAME = 60;

    /**
     * The sorts of a searched text the page offers (newest, oldest); null is by relevance.
     */
    public const SORTS = ['-created_at', 'created_at'];

    /**
     * A new filter of the user, the last one of the menu.
     *
     * @param  array<array-key, mixed>  $criteria  in the shape of the query string of the list
     *
     * @throws ValidationException
     */
    public function create(User $user, string $name, array $criteria, ?string $sort): DocumentFilter
    {
        $name = self::normalizeName($name);
        $stored = DocumentListCriteria::forStoring($criteria, $user);

        return $this->locked($user, function () use ($user, $name, $stored, $sort) {
            $own = DocumentFilter::query()->where('user_id', $user->id);
            if ((clone $own)->count() >= self::LIMIT) {
                throw ValidationException::withMessages(['name' => __('dms.document_filters.errors.limit', ['max' => self::LIMIT])]);
            }
            $filter = new DocumentFilter;
            $filter->forceFill(['user_id' => $user->id, 'sort_order' => (int) $own->max('sort_order') + 1]);

            return $this->write($filter, [...$this->named($user, $name, null), ...self::conditions($stored, $sort)]);
        });
    }

    /**
     * New criteria and sort of the filter (the sort is null without a searched text), and a new name when given.
     *
     * @param  array<array-key, mixed>  $criteria  in the shape of the query string of the list
     *
     * @throws ValidationException
     */
    public function update(User $user, DocumentFilter $filter, array $criteria, ?string $sort, ?string $name = null): DocumentFilter
    {
        $name = $name === null ? null : self::normalizeName($name);
        $stored = DocumentListCriteria::forStoring($criteria, $user);

        return $this->locked($user, function () use ($user, $filter, $name, $stored, $sort) {
            $own = $this->own($user, $filter);

            return $this->write($own, [...($name === null ? [] : $this->named($user, $name, $own->id)), ...self::conditions($stored, $sort)]);
        });
    }

    /**
     * A new name of the filter; its criteria stay as they are, also with a problem.
     *
     * @throws ValidationException
     */
    public function rename(User $user, DocumentFilter $filter, string $name): DocumentFilter
    {
        $name = self::normalizeName($name);

        return $this->locked($user, function () use ($user, $filter, $name) {
            $own = $this->own($user, $filter);

            return $this->write($own, $this->named($user, $name, $own->id));
        });
    }

    public function delete(User $user, DocumentFilter $filter): void
    {
        DocumentFilter::query()->where('user_id', $user->id)->whereKey($filter->id)->delete();
    }

    /**
     * A new order of the filters of the user: every own filter exactly once; another list (a foreign, missing or
     * missed id) is refused as an incomplete order and changes nothing.
     *
     * @param  list<int>  $ids  in the new order
     *
     * @throws ValidationException
     */
    public function reorder(User $user, array $ids): void
    {
        $this->locked($user, function () use ($user, $ids) {
            $own = array_map('intval', DocumentFilter::query()->where('user_id', $user->id)->pluck('id')->all());
            $given = $ids;
            sort($own);
            sort($given);
            if ($given !== $own) {
                throw ValidationException::withMessages(['ids' => __('dms.document_filters.errors.order_incomplete')]);
            }
            foreach ($ids as $position => $id) {
                DocumentFilter::query()->where('user_id', $user->id)->whereKey($id)->update(['sort_order' => $position + 1]);
            }
        });
    }

    /**
     * The filters of the user for the menu and the list, in their order: one query along the index (user_id, sort_order).
     *
     * @return list<array{id: int, name: string}>
     */
    public function forUser(User $user): array
    {
        return array_values(DocumentFilter::query()->where('user_id', $user->id)->orderBy('sort_order')->orderBy('id')->get(['id', 'name'])
            ->map(fn (DocumentFilter $filter) => ['id' => $filter->id, 'name' => $filter->name])->all());
    }

    /**
     * The name as stored: trimmed, every run of white space one space.
     */
    public static function normalizeName(string $name): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $name));
    }

    /**
     * The name as compared for uniqueness (refinement 5): Role::key of the normalized name (lower case, without
     * diacritics), except that a character without an ASCII form (an emoji, Chinese, Japanese) stays in lower case
     * instead of being dropped; repeated spaces are one and the outer ones are left out.
     */
    public static function nameKey(string $name): string
    {
        preg_match_all('/\X/u', self::normalizeName($name), $clusters);
        $key = '';
        $run = '';
        foreach ($clusters[0] as $cluster) {
            if (Str::ascii($cluster) === '') {
                $key .= Str::lower(Str::ascii($run)).mb_strtolower($cluster);
                $run = '';
            } else {
                $run .= $cluster;
            }
        }

        return trim((string) preg_replace('/ {2,}/', ' ', $key.Str::lower(Str::ascii($run))));
    }

    /**
     * Runs the write in a transaction holding the lock of the row of the owner.
     *
     * @template T
     *
     * @param  callable(): T  $write
     * @return T
     */
    private function locked(User $user, callable $write): mixed
    {
        return DB::transaction(function () use ($user, $write) {
            User::query()->whereKey($user->id)->lockForUpdate()->value('id');

            return $write();
        });
    }

    /**
     * The filter of the user read again under the lock; one deleted meanwhile answers 404.
     */
    private function own(User $user, DocumentFilter $filter): DocumentFilter
    {
        return DocumentFilter::query()->where('user_id', $user->id)->lockForUpdate()->findOrFail($filter->id);
    }

    /**
     * The name and its key, when no other filter of the user has the key.
     *
     * @return array{name: string, name_key: string}
     *
     * @throws ValidationException
     */
    private function named(User $user, string $name, ?int $except): array
    {
        $key = self::nameKey($name);
        if (DocumentFilter::query()->where('user_id', $user->id)->where('name_key', $key)->when($except !== null, fn ($query) => $query->whereKeyNot($except))->exists()) {
            throw self::nameTaken();
        }

        return ['name' => $name, 'name_key' => $key];
    }

    /**
     * The stored criteria and the sort, which is kept only with a searched text (T3).
     *
     * @return array{criteria: array<string, string|array<string, array<string, string>>>, sort: string|null}
     */
    private static function conditions(DocumentListCriteria $criteria, ?string $sort): array
    {
        return ['criteria' => $criteria->toParams(), 'sort' => $criteria->text() !== null && in_array($sort, self::SORTS, true) ? $sort : null];
    }

    /**
     * Saves the attributes; a name the unique index refuses answers like a taken one.
     *
     * @param  array<string, mixed>  $attributes
     *
     * @throws ValidationException
     */
    private function write(DocumentFilter $filter, array $attributes): DocumentFilter
    {
        try {
            $filter->forceFill($attributes)->save();
        } catch (QueryException $e) {
            throw ($e->errorInfo[1] ?? null) === 1062 ? self::nameTaken() : $e;
        }

        return $filter;
    }

    private static function nameTaken(): ValidationException
    {
        return ValidationException::withMessages(['name' => __('dms.document_filters.errors.name_taken')]);
    }
}
