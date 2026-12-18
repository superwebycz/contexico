<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\UpdateLocaleRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Users\UserAccounts;

class LocaleController extends Controller
{
    public function __construct(private readonly UserAccounts $accounts) {}

    /**
     * The own language of the signed-in user (milestone 21), also with a temporary password; null clears the choice.
     * A personal display setting: not audited.
     */
    public function update(UpdateLocaleRequest $request): UserResource
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $locale = $request->validated('locale');

        return new UserResource($this->accounts->setLocale($user, is_string($locale) ? $locale : null));
    }
}
