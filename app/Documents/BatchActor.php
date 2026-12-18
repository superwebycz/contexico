<?php

namespace App\Documents;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * The actor of a bulk change of documents (milestone 31, T8): the one place that builds the request in whose name the
 * services of the detail change a document when no live request of that person is at hand (a queued part) or when
 * every change should look the same (a small change in the request that started it). The audit then names the
 * person, never a module client, with the IP address of the request that started the change (null when unknown), and a
 * webhook of the change has no module as its origin; the policies see the person. The services themselves stay as
 * they are.
 */
final class BatchActor
{
    /**
     * A synthetic request of the actor from the IP address (null when unknown): its user is the actor, it carries no
     * module client.
     */
    public static function request(User $actor, ?string $ip): Request
    {
        $request = Request::create('/', 'POST', server: ['REMOTE_ADDR' => $ip]);
        $request->setUserResolver(fn () => $actor);

        return $request;
    }
}
