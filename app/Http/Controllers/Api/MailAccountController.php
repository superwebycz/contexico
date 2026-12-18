<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\MailAccountRequest;
use App\Http\Requests\Api\MailAccountTestRequest;
use App\Http\Resources\MailAccountResource;
use App\MailImport\MailAccounts;
use App\MailImport\MailboxChanged;
use App\MailImport\MailboxConnectionCheck;
use App\MailImport\MailboxErrors;
use App\MailImport\MailboxException;
use App\MailImport\MailboxTestRunning;
use App\MailImport\MicrosoftConnection;
use App\MailImport\MicrosoftSignIn;
use App\Models\MailAccount;
use App\System\Heartbeat;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use SensitiveParameter;

/**
 * Mailboxes of the import from email (milestone 30, T13), administrator only under throttle:admin; the routes that
 * carry a secret or connect also under throttle:user-secrets. The section of mailboxes reads this list, never
 * inbox/status, so it does not use up the limit of the folder scan (H6). Answers never carry the secret, the text of a
 * server or an address.
 */
class MailAccountController extends Controller
{
    /**
     * Receives the service that adds, changes and deletes mailboxes.
     */
    public function __construct(private readonly MailAccounts $accounts) {}

    /**
     * Every mailbox that is not deleted, by name, with the fixed limits of the import and, for the form of Microsoft 365,
     * the redirect URI, whether it may be used and the origin of the instance, all from APP_URL only (milestone 33, T10,
     * T11).
     */
    public function index(Heartbeat $heartbeat): AnonymousResourceCollection
    {
        $accounts = MailAccount::query()->withCount(MailAccounts::importingCount())->orderBy('name')->orderBy('id')->get();

        $redirect = MicrosoftSignIn::redirectUri();

        return MailAccountResource::collection($accounts)->additional(['meta' => ['limits' => MailAccounts::limits(), 'scheduler' => $heartbeat->status(Heartbeat::SCHEDULE)['status'],
            'redirect_uri' => $redirect, 'redirect_allowed' => MicrosoftSignIn::allowsRedirect($redirect), 'app_origin' => MicrosoftSignIn::appOrigin()]]);
    }

    /**
     * One mailbox; a deleted one answers 404.
     */
    public function show(MailAccount $mailAccount): MailAccountResource
    {
        return new MailAccountResource($mailAccount->loadCount(MailAccounts::importingCount()));
    }

    /**
     * Adds a mailbox, always switched off (refinement 1).
     */
    public function store(MailAccountRequest $request): JsonResponse
    {
        $account = $this->accounts->create($request, $request->settings(), $request->secret());

        return (new MailAccountResource($account->loadCount(MailAccounts::importingCount())))->response()->setStatusCode(201);
    }

    /**
     * Changes, switches on or switches off a mailbox. A save that leaves the mailbox switched on runs a test of the
     * connection first when it switches the mailbox on or changes its target, secret, watched folder or option of the
     * local network (MailAccounts::needsTest()); when it fails nothing is saved and the answer is 422 with the code of
     * the test.
     */
    public function update(MailAccountRequest $request, MailAccount $mailAccount): JsonResponse
    {
        $settings = $request->settings();
        $disconnected = MailAccounts::disconnects($settings, $mailAccount) && ($mailAccount->getRawOriginal('secret') !== null || $mailAccount->enabled);
        try {
            $account = $this->accounts->update($request, $mailAccount, $settings, $request->secret());
        } catch (MailboxTestRunning) {
            return self::testRunning();
        } catch (MailboxException $e) {
            return MailboxErrors::unprocessable($e->error, 'enabled', $e->addressClass, self::hint($e->error, $request->secret(), $mailAccount), $settings['auth']);
        } catch (MailboxChanged $e) {
            return self::changed($e);
        }

        return (new MailAccountResource($account->loadCount(MailAccounts::importingCount())))->additional(['meta' => ['disconnected' => $disconnected]])->response();
    }

    /**
     * Deletes a mailbox (refinement 11): its secret at once, its row stays hidden for the labels of its items.
     */
    public function destroy(Request $request, MailAccount $mailAccount): Response|JsonResponse
    {
        try {
            $this->accounts->delete($request, $mailAccount);
        } catch (MailboxChanged $e) {
            return self::changed($e);
        }

        return response()->noContent();
    }

    /**
     * Fetch now (refinement 5, T10): stamps the request on the switched-on mailbox and answers 202 with the mailbox; the
     * scheduler fetches it within a minute and the page reads the list until the run is after the request. Nothing
     * runs in this request and no job is queued. A switched-off mailbox answers 409 mailbox_disabled.
     */
    public function fetch(Request $request, MailAccount $mailAccount): JsonResponse
    {
        try {
            $account = $this->accounts->requestFetch($request, $mailAccount);
        } catch (MailboxChanged $e) {
            return self::changed($e);
        }
        if ($account === null) {
            $message = __('dms.inbox.import.mailboxes.fetch_disabled');

            return response()->json(['message' => $message, 'error' => ['code' => 'mailbox_disabled', 'message' => $message]], 409);
        }

        return (new MailAccountResource($account->loadCount(MailAccounts::importingCount())))->response()->setStatusCode(202);
    }

    /**
     * Test connection: 200 with ok and the folders, or with ok false and an own code; 422 only for invalid data, 429
     * while the administrator runs another test.
     */
    public function test(MailAccountTestRequest $request, MailboxConnectionCheck $check): JsonResponse
    {
        $account = $request->mailAccount();

        try {
            $result = $check->run($request, $account, $request->settings(), $request->secret() ?? ($account?->auth === MailAccount::AUTH_PASSWORD ? $account->plainSecret() : null));
        } catch (MailboxTestRunning) {
            return self::testRunning();
        }

        if ($result['ok']) {
            return response()->json(['data' => ['ok' => true, 'folders' => $result['folders']]]);
        }
        $error = $result['error'] ?? 'server_error';
        $hint = self::hint($error, $request->secret(), $account);

        return response()->json(['data' => array_filter(['ok' => false, 'error' => $error, 'message' => MailboxErrors::message($error, $result['address_class'], $request->authType()), 'folders' => $result['folders'],
            'hint' => $hint, 'hint_message' => $hint === null ? null : MailboxErrors::hintMessage($hint)], fn (mixed $value) => $value !== null)]);
    }

    public function microsoftStart(Request $request, MailAccount $mailAccount, MicrosoftConnection $connection): JsonResponse
    {
        try {
            $url = $connection->start($request, $mailAccount);
        } catch (MailboxChanged $e) {
            return self::changed($e);
        } catch (MailboxException $e) {
            $message = MailboxErrors::message($e->error, null, MailAccount::AUTH_MICROSOFT);

            return response()->json(['message' => $message, 'error' => ['code' => $e->error, 'message' => $message, 'app_origin' => MicrosoftSignIn::appOrigin()]], 422);
        }

        return response()->json(['data' => ['url' => $url]]);
    }

    public function microsoftComplete(Request $request, MicrosoftConnection $connection): JsonResponse
    {
        $result = $connection->complete($request);
        $test = $result['test'];

        return response()->json(['data' => [
            'ok' => $result['ok'],
            'error' => $result['error'],
            'message' => $result['error'] === null ? null : self::connectMessage($result['error'], null),
            'aadsts' => $result['aadsts'],
            'mailbox' => $result['mailbox'] === null ? null : new MailAccountResource($result['mailbox']->loadCount(MailAccounts::importingCount())),
            'test' => $test === null ? null : ['ok' => $test['ok'], 'error' => $test['error'], 'message' => $test['error'] === null ? null : self::connectMessage($test['error'], $test['address_class'])],
        ]]);
    }

    private static function connectMessage(string $code, ?string $addressClass): string
    {
        return in_array($code, ['mailbox_gone', 'mailbox_changed', 'test_running'], true)
            ? (string) __('dms.inbox.import.mailboxes.'.$code)
            : MailboxErrors::message($code, $addressClass, MailAccount::AUTH_MICROSOFT);
    }

    /**
     * The hint to a failed test (P0-R4): non_ascii_secret when the login was refused and the secret used has a
     * character outside ASCII. The secret typed in the request is judged when there is one, otherwise the stored
     * secret of the mailbox; only the yes or no of the model leaves.
     */
    private static function hint(string $error, #[SensitiveParameter] ?string $typed, ?MailAccount $account): ?string
    {
        return MailboxErrors::hint($error, fn (): bool => $typed !== null ? MailAccount::hasNonAscii($typed) : $account?->secretHasNonAscii() === true);
    }

    /**
     * The answer when another administrator deleted (404 mailbox_gone) or changed (409 mailbox_changed) the mailbox
     * while this request ran; nothing was saved.
     */
    private static function changed(MailboxChanged $e): JsonResponse
    {
        $message = __('dms.inbox.import.mailboxes.'.$e->code());

        return response()->json(['message' => $message, 'error' => ['code' => $e->code(), 'message' => $message]], $e->gone ? 404 : 409);
    }

    /**
     * The answer to a second test of the same administrator while the first one runs.
     */
    private static function testRunning(): JsonResponse
    {
        $message = __('dms.inbox.import.mailboxes.test_running');

        return response()->json(['message' => $message, 'error' => ['code' => 'test_running', 'message' => $message]], 429);
    }
}
