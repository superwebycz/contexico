<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A role (milestone 14): a name and the document types its members see. The system role Správce
 * (is_admin) is read only and the only role with administration; the system role Uživatel may be edited or
 * deleted like any other role. New users get the one role marked as default, which cannot be deleted.
 *
 * @property int $id
 * @property string $name
 * @property string $name_key
 * @property string|null $description
 * @property bool $is_system
 * @property bool $is_admin
 * @property bool $is_default
 * @property bool $all_types
 * @property bool $sees_all_documents
 * @property bool $can_process_inbox
 */
#[Fillable(['name', 'name_key', 'description', 'all_types', 'sees_all_documents', 'can_process_inbox'])]
class Role extends Model
{
    /**
     * @var list<int>|null|false
     */
    private array|false|null $typeIds = false;

    protected static function booted(): void
    {
        static::saved(fn (Role $role) => $role->forgetTypeIds());
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_system' => 'boolean', 'is_admin' => 'boolean', 'is_default' => 'boolean', 'all_types' => 'boolean', 'sees_all_documents' => 'boolean', 'can_process_inbox' => 'boolean'];
    }

    /**
     * @return HasMany<User, $this>
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * @return BelongsToMany<DocumentType, $this>
     */
    public function documentTypes(): BelongsToMany
    {
        return $this->belongsToMany(DocumentType::class, 'role_document_types');
    }

    /**
     * The name as compared for uniqueness: without case, diacritics and repeated spaces.
     */
    public static function key(string $name): string
    {
        return Str::lower(Str::ascii((string) preg_replace('/\s+/u', ' ', trim($name))));
    }

    public static function administrator(): self
    {
        return self::query()->where('is_admin', true)->orderBy('id')->firstOrFail();
    }

    /**
     * The role new users get: the one role marked as default (milestone 14 cleanup), whatever its name.
     */
    public static function defaultRole(): ?self
    {
        return self::query()->where('is_default', true)->orderBy('id')->first();
    }

    /**
     * The role meant by the text value of the API before milestone 14 ("admin", "user").
     */
    public static function legacyId(mixed $value): ?int
    {
        return match ($value) {
            'admin' => self::administrator()->id,
            'user' => self::defaultRole()?->id,
            default => null,
        };
    }

    public function isLocked(): bool
    {
        return $this->is_admin;
    }

    /**
     * Ids of the document types the members may see; null = every type, including future ones.
     *
     * @return list<int>|null
     */
    public function typeIds(): ?array
    {
        if ($this->typeIds === false) {
            $this->typeIds = $this->all_types ? null : array_values(array_map('intval', $this->documentTypes()->pluck('document_types.id')->all()));
        }

        return $this->typeIds;
    }

    public function forgetTypeIds(): void
    {
        $this->typeIds = false;
    }

    public function refresh(): static
    {
        $this->forgetTypeIds();

        return parent::refresh();
    }
}
