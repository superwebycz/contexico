<?php

namespace App\Users;

use App\Audit\AuditLog;
use App\Enums\ApprovalInstanceStatus;
use App\Enums\ApprovalStepStatus;
use App\Enums\AuditEventType;
use App\Enums\InboxItemStatus;
use App\Models\ClassificationRule;
use App\Models\InboxItem;
use App\Models\Role;
use App\Models\User;
use App\Roles\RoleNames;
use App\Settings\AppSettings;
use App\Settings\Locales;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Administration of user accounts. Users are never deleted (documents, approvals and the audit point to
 * them); a deactivated account cannot sign in and loses every token and session at once.
 */
class UserAccounts
{
    public function __construct(private readonly AuditLog $audit, private readonly AppSettings $settings) {}

    /**
     * A fresh installation: nobody has an account yet, so the first administrator may still be created.
     */
    public function noneExist(): bool
    {
        return ! User::query()->exists();
    }

    /**
     * @param  array{name: string, email: string, role_id: int, password?: string|null}  $data
     * @return array{user: User, temporary_password: string|null}
     */
    public function create(Request $request, array $data): array
    {
        $temporary = ($data['password'] ?? null) === null ? PasswordPolicy::temporary() : null;

        $user = DB::transaction(function () use ($request, $data, $temporary) {
            $user = new User;
            $user->forceFill([
                'name' => $data['name'],
                'email' => $data['email'],
                'role_id' => $data['role_id'],
                'password' => $temporary ?? $data['password'],
                'active' => true,
                'must_change_password' => true,
            ])->save();
            $this->audit->recordUser($request, AuditEventType::UserCreated, $user->id, ['role' => $user->role->name, 'generated_password' => $temporary !== null]);

            return $user;
        });

        return ['user' => $user->refresh(), 'temporary_password' => $temporary];
    }

    /**
     * @param  array{name: string, email: string, role_id: int}  $data
     */
    public function update(Request $request, User $user, array $data): User
    {
        return DB::transaction(function () use ($request, $user, $data) {
            $locked = $this->lockAdmins($user);
            $previousRole = $locked->role;
            $role = Role::query()->findOrFail($data['role_id']);

            if ($role->id !== $previousRole->id && $locked->id === $request->user()?->getAuthIdentifier()) {
                throw new ConflictHttpException(__('dms.users.errors.own_role'));
            }

            if ($previousRole->is_admin && ! $role->is_admin && $locked->active && $this->otherActiveAdmins($locked) === 0) {
                throw new ConflictHttpException(__('dms.users.errors.last_admin'));
            }

            $changed = array_keys(array_filter([
                'name' => $locked->name !== $data['name'],
                'email' => $locked->email !== $data['email'],
            ]));
            $locked->forceFill(['name' => $data['name'], 'email' => $data['email'], 'role_id' => $role->id])->save();
            $locked->setRelation('role', $role);

            if ($changed !== []) {
                $this->audit->recordUser($request, AuditEventType::UserUpdated, $locked->id, ['fields' => $changed]);
            }

            if ($previousRole->id !== $role->id) {
                $this->audit->recordUser($request, AuditEventType::UserRoleChanged, $locked->id, ['from' => $previousRole->name, 'to' => $role->name, 'from_role_id' => $previousRole->id, 'to_role_id' => $role->id]);
            }

            return $locked;
        });
    }

    /**
     * What deactivating the user would affect (counts only).
     *
     * @return array{sole_approver_steps: int, shared_approver_steps: int, workflow_levels: int, workflow_levels_without_approver: int, inbox_items: int, classification_rules: int}
     */
    public function impact(User $user): array
    {
        $steps = DB::table('approval_step_approvers as a')
            ->join('approval_steps as s', 's.id', '=', 'a.approval_step_id')
            ->join('approval_instances as i', 'i.id', '=', 's.approval_instance_id')
            ->where('a.user_id', $user->id)
            ->where('s.status', ApprovalStepStatus::Active->value)
            ->where('i.status', ApprovalInstanceStatus::InProgress->value)
            ->select('s.id')
            ->selectSub($this->otherActive('approval_step_approvers', 'approval_step_id', 's.id', $user), 'others')
            ->get();
        $levels = DB::table('workflow_level_approvers as w')
            ->where('w.user_id', $user->id)
            ->select('w.workflow_level_id')
            ->selectSub($this->otherActive('workflow_level_approvers', 'workflow_level_id', 'w.workflow_level_id', $user), 'others')
            ->get();

        return [
            'sole_approver_steps' => $steps->where('others', 0)->count(),
            'shared_approver_steps' => $steps->where('others', '>', 0)->count(),
            'workflow_levels' => $levels->count(),
            'workflow_levels_without_approver' => $levels->where('others', 0)->count(),
            'inbox_items' => InboxItem::query()->where('assigned_to', $user->id)->where('status', InboxItemStatus::New->value)->count(),
            'classification_rules' => ClassificationRule::query()->where('assign_to_user_id', $user->id)->count(),
        ];
    }

    public function deactivate(Request $request, User $user, User $admin): User
    {
        return DB::transaction(function () use ($request, $user, $admin) {
            $locked = $this->lockAdmins($user);

            if ($locked->id === $admin->id) {
                throw new ConflictHttpException(__('dms.users.errors.self_deactivation'));
            }

            if (! $locked->active) {
                return $locked;
            }

            if ($locked->isAdmin() && $this->otherActiveAdmins($locked) === 0) {
                throw new ConflictHttpException(__('dms.users.errors.last_admin'));
            }

            $impact = $this->impact($locked);
            $locked->forceFill(['active' => false, 'deactivated_at' => Carbon::now()])->save();
            $this->revokeAccess($locked);

            InboxItem::query()->where('assigned_to', $locked->id)->where('status', InboxItemStatus::New->value)->lockForUpdate()->get()
                ->each(function (InboxItem $item) use ($locked) {
                    $item->forceFill(['assigned_to' => null])->save();
                    $this->audit->recordUser(null, AuditEventType::UserUnassignedOnDeactivation, $locked->id, ['item_id' => $item->id]);
                });

            $this->audit->recordUser($request, AuditEventType::UserDeactivated, $locked->id, $impact);

            return $locked;
        });
    }

    public function reactivate(Request $request, User $user): User
    {
        return DB::transaction(function () use ($request, $user) {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);

            if ($locked->active) {
                return $locked;
            }

            $locked->forceFill(['active' => true, 'deactivated_at' => null])->save();
            $this->audit->recordUser($request, AuditEventType::UserReactivated, $locked->id);

            return $locked;
        });
    }

    public function resetPassword(Request $request, User $user, User $admin): string
    {
        if ($user->id === $admin->id) {
            throw new ConflictHttpException(__('dms.users.errors.self_reset'));
        }

        $temporary = PasswordPolicy::temporary();

        DB::transaction(function () use ($request, $user, $temporary) {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            $locked->forceFill(['password' => $temporary, 'must_change_password' => true])->save();
            $this->revokeAccess($locked);
            $this->audit->recordUser($request, AuditEventType::UserPasswordReset, $locked->id);
        });

        return $temporary;
    }

    /**
     * Own password change: every other token and session of the user stops working, the current one stays.
     */
    /**
     * The first administrator of a fresh installation (contexico:install, or the page /setup in the browser): same
     * rules as the user administration, no temporary password (the installer chose it), audited as a system action.
     * The browser also chooses the language: the system roles get their names in it and it becomes the default language
     * of the instance. The row of the role Správce is locked first, so two simultaneous attempts never both succeed.
     *
     * @throws ValidationException
     * @throws ConflictHttpException when somebody already has an account
     */
    public function createFirstAdministrator(string $name, string $email, string $password, ?Request $request = null, ?string $locale = null): User
    {
        $data = Validator::make(['name' => trim($name), 'email' => trim($email), 'password' => $password], [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email:rfc', 'max:255', Rule::unique('users', 'email')],
            'password' => ['required', 'string', PasswordPolicy::rule()],
        ])->validate();

        return DB::transaction(function () use ($data, $request, $locale) {
            Role::query()->whereKey(Role::administrator()->id)->lockForUpdate()->firstOrFail();
            if (User::query()->lockForUpdate()->exists()) {
                throw new ConflictHttpException(__('dms.setup.done'));
            }
            if ($locale !== null) {
                RoleNames::storeSystemNames($locale);
            }

            $user = new User;
            $role = Role::administrator();
            $user->forceFill([...$data, 'role_id' => $role->id, 'active' => true, 'must_change_password' => false, 'password_changed_at' => Carbon::now()])->save();
            $this->audit->recordUser($request, AuditEventType::UserCreated, $user->id, ['role' => $role->name, 'generated_password' => false, 'via' => $request === null ? 'install' : 'setup']);
            if ($request !== null && $locale !== null) {
                $this->settings->set($request, $user, AppSettings::DEFAULT_LOCALE, $locale);
            }

            return $user;
        });
    }

    /**
     * A fictitious user of the demo data (contexico:demo-seed): active, no forced password change, audited as a
     * system action. The caller shows the password once.
     */
    public function createDemoUser(string $name, string $email, string $password, ?Role $role = null): User
    {
        $role ??= Role::defaultRole() ?? throw new \LogicException('The default role is missing.');
        $user = new User;
        $user->forceFill(['name' => $name, 'email' => $email, 'password' => $password, 'role_id' => $role->id, 'active' => true, 'must_change_password' => false])->save();
        $this->audit->recordUser(null, AuditEventType::UserCreated, $user->id, ['role' => $role->name, 'generated_password' => true, 'via' => 'demo']);

        return $user;
    }

    public function changePassword(Request $request, User $user, string $password): void
    {
        DB::transaction(function () use ($request, $user, $password) {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            $locked->forceFill(['password' => $password, 'must_change_password' => false, 'password_changed_at' => Carbon::now()])->save();
            $token = $user->currentAccessToken();
            $this->revokeAccess($locked, $token !== null && method_exists($token, 'getKey') ? (int) $token->getKey() : null, $request->hasSession() ? $request->session()->getId() : null);
            $this->audit->recordUser($request, AuditEventType::UserPasswordChanged, $locked->id);
        });

        if ($request->hasSession()) {
            $request->session()->put('password_hash_web', $user->refresh()->getAuthPassword());
        }
    }

    /**
     * The user's own language of the interface, or null for no own choice — the only place it is written. A personal
     * display setting: not audited.
     */
    public function setLocale(User $user, ?string $locale): User
    {
        $user->forceFill(['locale' => Locales::supported($locale)])->save();

        return $user;
    }

    private function revokeAccess(User $user, ?int $exceptTokenId = null, ?string $exceptSessionId = null): void
    {
        $user->tokens()->when($exceptTokenId !== null, fn ($query) => $query->whereKeyNot($exceptTokenId))->delete();

        if (config('session.driver') === 'database') {
            DB::table((string) config('session.table', 'sessions'))->where('user_id', $user->id)
                ->when($exceptSessionId !== null, fn (Builder $query) => $query->where('id', '!=', $exceptSessionId))
                ->delete();
        }

        $user->forceFill(['remember_token' => null])->save();
    }

    private function lockAdmins(User $user): User
    {
        User::query()->whereIn('role_id', Role::query()->where('is_admin', true)->select('id'))->lockForUpdate()->get(['id']);

        return User::query()->lockForUpdate()->findOrFail($user->id);
    }

    private function otherActiveAdmins(User $user): int
    {
        return User::query()->active()->whereIn('role_id', Role::query()->where('is_admin', true)->select('id'))->whereKeyNot($user->id)->count();
    }

    private function otherActive(string $pivot, string $column, string $outer, User $user): Builder
    {
        return DB::table("$pivot as o")
            ->join('users as u', 'u.id', '=', 'o.user_id')
            ->whereColumn("o.$column", $outer)
            ->where('o.user_id', '!=', $user->id)
            ->where('u.active', true)
            ->selectRaw('COUNT(*)');
    }
}
