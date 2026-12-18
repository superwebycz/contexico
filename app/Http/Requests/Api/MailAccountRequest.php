<?php

namespace App\Http\Requests\Api;

use App\MailImport\MailAccounts;
use App\MailImport\MailboxErrors;
use App\MailImport\MailboxNames;
use App\MailImport\MailboxTarget;
use App\Models\MailAccount;
use App\Webhooks\AddressGuard;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\MessageBag;
use Illuminate\Validation\Rule;

/**
 * Adding and changing a mailbox (milestone 30, T3, T4, T13, refinements 1 and 4). A change sends only the fields it
 * changes; the checks run on the stored settings with the change applied. Besides the usual field errors, a refusal
 * with an own code (invalid_folder, insecure_remote, secret_required, secret_unreadable, reconnect_required) answers
 * 422 with the code in error.code: folder names without control characters and the folder to move to never the watched
 * one, no encryption only to this machine, the secret typed again whenever the target changes, and switching on never
 * with a secret that cannot be read. A mailbox of Microsoft 365 (milestone 33, T10) never takes a secret, has the fixed
 * server of Microsoft and is switched on or tested only while it is connected. A new mailbox is always saved switched
 * off.
 */
class MailAccountRequest extends FormRequest
{
    /**
     * The longest secret in characters.
     */
    public const SECRET_MAX = 1024;

    /**
     * The first refusal with an own code: [code, field, class of the address].
     *
     * @var array{0: string, 1: string, 2: string|null}|null
     */
    private ?array $refusal = null;

    private ?MailAccount $resolved = null;

    private bool $isResolved = false;

    /**
     * The route group already limits mailboxes to administrators.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $required = $this->mailAccount() === null ? 'required' : 'sometimes';
        $auth = $this->authType();
        $signIn = $this->mailAccount()?->auth === $auth ? 'sometimes' : 'required';
        $rules = $auth === MailAccount::AUTH_MICROSOFT ? [
            'auth' => ['sometimes', 'string', Rule::in(MailAccount::AUTHS)],
            'ms_client_id' => [$signIn, 'string', 'max:64'],
            'ms_tenant' => [$signIn, 'string', 'max:255'],
            'username' => ['sometimes', 'nullable', 'string', 'max:255'],
            'secret' => ['prohibited'],
        ] : [
            'auth' => ['sometimes', 'string', Rule::in(MailAccount::AUTHS)],
            'host' => [$signIn, 'string', 'max:255'],
            'port' => ['sometimes', 'nullable', 'integer', 'between:1,65535'],
            'encryption' => [$signIn, 'string', Rule::in(MailAccount::ENCRYPTIONS)],
            'private_network' => ['sometimes', 'boolean:strict'],
            'username' => [$signIn, 'string', 'max:255'],
            'secret' => ['sometimes', 'nullable', 'string', 'max:'.self::SECRET_MAX],
        ];
        $rules += [
            'folder' => ['sometimes', 'required', 'string', 'max:255'],
            'after_action' => ['sometimes', 'string', Rule::in(MailAccount::AFTER_ACTIONS)],
            'processed_folder' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
        if (! $this->testing()) {
            $rules['name'] = [$required, 'string', 'max:120', Rule::unique('mail_accounts', 'name')->whereNull('deleted_at')->ignore($this->mailAccount()?->id)];
        }
        if (! $this->testing() && $this->mailAccount() !== null) {
            $rules['enabled'] = ['sometimes', 'boolean:strict'];
        }

        return $rules;
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->checkSettings($validator)];
    }

    /**
     * The stored mailbox the request changes or tests; null for a new one.
     */
    public function mailAccount(): ?MailAccount
    {
        if (! $this->isResolved) {
            $this->resolved = $this->resolveMailAccount();
            $this->isResolved = true;
        }

        return $this->resolved;
    }

    /**
     * The settings to save or to test: the stored ones (or the defaults of a new mailbox) with the fields of the
     * request applied. A field that failed validation keeps the stored value, so the checks never read a wrong type.
     *
     * @return array{name: string, auth: string, host: string, port: int, encryption: string, private_network: bool, username: string, ms_client_id: string|null, ms_tenant: string|null, folder: string, after_action: string, processed_folder: string|null, enabled: bool}
     */
    public function settings(?MessageBag $errors = null): array
    {
        $account = $this->mailAccount();
        $stored = $account === null ? MailAccounts::defaults() : MailAccounts::settingsOf($account);
        $fields = array_keys($this->rules());
        $given = fn (string $field): bool => in_array($field, $fields, true) && $this->exists($field) && $errors?->has($field) !== true;
        $text = fn (string $field, string $current): string => $given($field) && is_string($this->input($field)) ? (string) $this->input($field) : $current;
        $flag = fn (string $field, bool $current): bool => $given($field) && is_bool($this->input($field)) ? (bool) $this->input($field) : $current;
        $encryption = $text('encryption', $stored['encryption']);
        $port = match (true) {
            $given('port') && is_numeric($this->input('port')) => (int) $this->input('port'),
            ($given('port') && $this->input('port') === null) || $encryption !== $stored['encryption'] => null,
            default => $stored['port'],
        };
        $target = $given('processed_folder') ? $this->input('processed_folder') : $stored['processed_folder'];
        $id = fn (string $field, ?string $current): ?string => $given($field) && is_string($this->input($field)) ? strtolower(trim((string) $this->input($field))) : $current;

        $settings = [
            'name' => $text('name', $stored['name']),
            'auth' => $this->authType(),
            'host' => $text('host', $stored['host']),
            'port' => $port ?? MailAccounts::DEFAULT_PORTS[$encryption] ?? MailAccounts::DEFAULT_PORTS[MailAccount::ENCRYPTION_SSL],
            'encryption' => $encryption,
            'private_network' => $flag('private_network', $stored['private_network']),
            'username' => $text('username', $stored['username']),
            'ms_client_id' => null,
            'ms_tenant' => null,
            'folder' => $text('folder', $stored['folder']),
            'after_action' => $text('after_action', $stored['after_action']),
            'processed_folder' => is_string($target) && $target !== '' ? $target : null,
            'enabled' => $flag('enabled', $stored['enabled']),
        ];
        if ($settings['auth'] === MailAccount::AUTH_MICROSOFT) {
            $settings = [...$settings, 'host' => MailboxTarget::MICROSOFT_HOST, 'port' => MailboxTarget::MICROSOFT_PORT, 'encryption' => MailAccount::ENCRYPTION_SSL, 'private_network' => false,
                'username' => $given('username') && $this->input('username') === null ? '' : $settings['username'],
                'ms_client_id' => $id('ms_client_id', $stored['ms_client_id']), 'ms_tenant' => $id('ms_tenant', $stored['ms_tenant'])];
        }
        if ($account !== null && MailAccounts::disconnects($settings, $account)) {
            $settings['enabled'] = false;
        }

        return $settings;
    }

    public function authType(): string
    {
        $auth = $this->input('auth');

        return is_string($auth) && in_array($auth, MailAccount::AUTHS, true) ? $auth : ($this->mailAccount()->auth ?? MailAccount::AUTH_PASSWORD);
    }

    /**
     * The secret typed in this request; null when none was typed (the stored one stays).
     */
    public function secret(): ?string
    {
        $secret = $this->input('secret');

        return is_string($secret) && trim($secret) !== '' ? $secret : null;
    }

    /**
     * A test of the connection checks the settings like saving does, but has no name and does not switch on.
     */
    protected function testing(): bool
    {
        return false;
    }

    /**
     * The mailbox of the route; tests take it from the field id.
     */
    protected function resolveMailAccount(): ?MailAccount
    {
        $account = $this->route('mailAccount');

        return $account instanceof MailAccount ? $account : null;
    }

    /**
     * A refusal with an own code answers 422 with the field errors and the code (MailboxErrors::CODES).
     */
    protected function failedValidation(Validator $validator): void
    {
        if ($this->refusal !== null) {
            [$code, , $class] = $this->refusal;
            $message = MailboxErrors::message($code, $class, $this->authType());

            throw new HttpResponseException(response()->json(['message' => $validator->errors()->first(), 'errors' => $validator->errors()->toArray(), 'error' => ['code' => $code, 'message' => $message]], 422));
        }

        parent::failedValidation($validator);
    }

    /**
     * The checks across fields on the settings with the change applied (T3, T4, refinement 4).
     */
    private function checkSettings(Validator $validator): void
    {
        $errors = $validator->errors();
        $settings = $this->settings($errors);
        $secret = $this->secret();
        $account = $this->mailAccount();

        if (! $errors->has('host') && $settings['host'] !== '' && ! AddressGuard::isHost($settings['host'])) {
            $errors->add('host', __('dms.inbox.import.mailboxes.validation.host'));
        }
        if (! $errors->has('username') && ! MailboxNames::validCredential($settings['username'])) {
            $errors->add('username', __('dms.inbox.import.mailboxes.validation.credential'));
        }
        if (! $errors->has('secret') && $secret !== null && ! MailboxNames::validCredential($secret)) {
            $errors->add('secret', __('dms.inbox.import.mailboxes.validation.credential'));
        }
        $this->checkFolders($validator, $settings);
        if (! $errors->hasAny(['host', 'port', 'encryption']) && $settings['encryption'] === MailAccount::ENCRYPTION_NONE && ! $this->onlyThisMachine($settings['host'], $settings['port'])) {
            $this->refuse($validator, 'insecure_remote', 'encryption');
        }
        if ($settings['auth'] === MailAccount::AUTH_MICROSOFT) {
            $this->checkMicrosoft($validator, $settings);

            return;
        }
        if ($secret !== null || $errors->has('secret')) {
            return;
        }
        $state = $account?->secretState();
        $wantsSecret = $this->testing() || ($account !== null && MailAccounts::needsTest($settings, $account, false));
        if ($account === null || MailAccounts::targetChanged($settings, $account) || ($wantsSecret && $state === MailAccount::SECRET_NONE)) {
            $this->refuse($validator, 'secret_required', 'secret');
        } elseif (! $this->testing() && $wantsSecret && $state === MailAccount::SECRET_UNREADABLE) {
            $this->refuse($validator, 'secret_unreadable', 'secret');
        }
    }

    /**
     * @param  array{name: string, auth: string, host: string, port: int, encryption: string, private_network: bool, username: string, ms_client_id: string|null, ms_tenant: string|null, folder: string, after_action: string, processed_folder: string|null, enabled: bool}  $settings
     */
    private function checkMicrosoft(Validator $validator, array $settings): void
    {
        $errors = $validator->errors();
        $account = $this->mailAccount();
        if (! $errors->has('ms_client_id') && ($settings['ms_client_id'] === null || ! MailboxNames::validClientId($settings['ms_client_id']))) {
            $errors->add('ms_client_id', __('dms.inbox.import.mailboxes.validation.client_id'));
        }
        if (! $errors->has('ms_tenant') && ($settings['ms_tenant'] === null || ! MailboxNames::validTenant($settings['ms_tenant']))) {
            $errors->add('ms_tenant', __('dms.inbox.import.mailboxes.validation.tenant'));
        }
        $connected = $account !== null && ! MailAccounts::disconnects($settings, $account) && $account->secretState() === MailAccount::SECRET_SET;
        if (! $connected && ($this->testing() || ($account !== null && MailAccounts::needsTest($settings, $account, false)))) {
            $this->refuse($validator, 'reconnect_required', $this->testing() ? 'id' : 'enabled');
        }
    }

    /**
     * Folder names go into IMAP commands (T4): valid UTF-8 without control characters and at most 255 characters; the
     * folder to move to is never the watched folder, INBOX compared without case (P0-T14), not even the default one.
     *
     * @param  array{folder: string, after_action: string, processed_folder: string|null}  $settings
     */
    private function checkFolders(Validator $validator, array $settings): void
    {
        $errors = $validator->errors();
        if ($errors->has('folder')) {
            return;
        }
        if (! MailboxNames::validFolder($settings['folder'])) {
            $this->refuse($validator, 'invalid_folder', 'folder', __('dms.inbox.import.mailboxes.validation.folder'));

            return;
        }
        if ($errors->has('processed_folder')) {
            return;
        }
        $target = $settings['processed_folder'];
        if ($target !== null && ! MailboxNames::validFolder($target)) {
            $this->refuse($validator, 'invalid_folder', 'processed_folder', __('dms.inbox.import.mailboxes.validation.folder'));
        } elseif ($settings['after_action'] === MailAccount::AFTER_MOVE && in_array(true, array_map(fn (string $name) => self::sameFolder($name, $settings['folder']), $target === null ? ['Contexico/Processed', 'Contexico.Processed'] : [$target]), true)) {
            $this->refuse($validator, 'invalid_folder', 'processed_folder', __('dms.inbox.import.mailboxes.validation.same_folder'));
        }
    }

    /**
     * Whether two folder names name the same folder: INBOX in any case, every other name exactly.
     */
    private static function sameFolder(string $first, string $second): bool
    {
        return $first === $second || (strcasecmp($first, MailAccount::DEFAULT_FOLDER) === 0 && strcasecmp($second, MailAccount::DEFAULT_FOLDER) === 0);
    }

    /**
     * No encryption only to this machine (refinement 4): every address of the host is loopback. The adapter checks it
     * again at every connection, because a name may later point elsewhere.
     */
    private function onlyThisMachine(string $host, int $port): bool
    {
        $checked = app(AddressGuard::class)->checkHost($host, $port, true);

        return $checked['ok'] && array_filter($checked['addresses'], fn (array $address) => $address['class'] !== AddressGuard::CLASS_LOOPBACK) === [];
    }

    /**
     * Adds the error to the field and remembers the first code for the answer.
     */
    private function refuse(Validator $validator, string $code, string $field, ?string $message = null): void
    {
        $validator->errors()->add($field, $message ?? MailboxErrors::message($code, null, $this->authType()));
        $this->refusal ??= [$code, $field, null];
    }
}
