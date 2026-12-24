<?php

namespace App\Roles;

use App\Models\Role;
use App\Settings\Locales;

/**
 * The names of the system roles in the language of the reader (milestone 21, decision 5A): Správce always, Uživatel
 * only while it carries one of its system names; a renamed Uživatel and every other role show their stored names. The
 * names of both system roles in every language of config/contexico.php are reserved for them.
 */
final class RoleNames
{
    /**
     * The name of the role as shown to the reader.
     */
    public static function display(Role $role): string
    {
        return match (true) {
            $role->is_admin => (string) __('dms.users.roles.admin'),
            self::isSystemUser($role) && in_array($role->name_key, self::userKeys(), true) => (string) __('dms.users.roles.user'),
            default => $role->name,
        };
    }

    /**
     * The keys (Role::key) of the names of both system roles in every language: today spravce, administrator,
     * uzivatel and user.
     *
     * @return list<string>
     */
    public static function reservedKeys(): array
    {
        return self::keys(['dms.users.roles.admin', 'dms.users.roles.user']);
    }

    /**
     * The keys of the names of the system role Uživatel in every language: today uzivatel and user.
     *
     * @return list<string>
     */
    public static function userKeys(): array
    {
        return self::keys(['dms.users.roles.user']);
    }

    /**
     * Whether a new role (null) or a renamed one may not carry the name: its key is reserved, unless the role is the
     * system role Uživatel getting one of its own system names. A role that keeps its key is not renamed.
     */
    public static function isReservedFor(string $name, ?Role $role): bool
    {
        $key = Role::key($name);
        if (! in_array($key, self::reservedKeys(), true) || $role?->name_key === $key) {
            return false;
        }

        return ! ($role !== null && self::isSystemUser($role) && in_array($key, self::userKeys(), true));
    }

    /**
     * The name to store: the system role Uživatel that still carries a system name keeps its stored name when it gets
     * one of its system names (saving the form in another language does not rename it), else the given name.
     */
    public static function stored(Role $role, string $name): string
    {
        $userKeys = self::userKeys();

        return self::isSystemUser($role) && in_array($role->name_key, $userKeys, true) && in_array(Role::key($name), $userKeys, true) ? $role->name : $name;
    }

    /**
     * Stores the names of both system roles in the given language (the first setup in the browser); a renamed Uživatel
     * keeps its name.
     */
    public static function storeSystemNames(string $locale): void
    {
        $userKeys = self::userKeys();

        foreach (Role::query()->where('is_system', true)->orderBy('id')->get() as $role) {
            if (! $role->is_admin && ! in_array($role->name_key, $userKeys, true)) {
                continue;
            }
            $name = trans($role->is_admin ? 'dms.users.roles.admin' : 'dms.users.roles.user', [], $locale);
            if (is_string($name)) {
                $role->forceFill(['name' => $name, 'name_key' => Role::key($name)])->save();
            }
        }
    }

    private static function isSystemUser(Role $role): bool
    {
        return $role->is_system && ! $role->is_admin;
    }

    /**
     * @param  list<string>  $translationKeys
     * @return list<string>
     */
    private static function keys(array $translationKeys): array
    {
        $keys = [];
        foreach (Locales::codes() as $code) {
            foreach ($translationKeys as $translationKey) {
                $name = trans($translationKey, [], $code);
                if (is_string($name)) {
                    $keys[] = Role::key($name);
                }
            }
        }

        return array_values(array_unique($keys));
    }
}
