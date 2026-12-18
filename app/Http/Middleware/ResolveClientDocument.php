<?php

namespace App\Http\Middleware;

use App\ExtApi\ClientContext;
use App\Models\Document;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * For writes of modules: the {id} must be a document created by this client, otherwise 404. Puts it into the
 * route as "document", so the same form requests as the web UI validate the input.
 */
class ResolveClientDocument
{
    public function handle(Request $request, Closure $next): Response
    {
        $client = ClientContext::of($request);
        $route = $request->route();
        $id = is_object($route) ? $route->parameter('id') : null;
        $document = Document::query()->where('created_via_client_id', $client->id)->find(is_numeric($id) ? (int) $id : 0);

        abort_if($document === null || ! is_object($route), 404);
        $route->setParameter('document', $document);

        return $next($request);
    }
}
