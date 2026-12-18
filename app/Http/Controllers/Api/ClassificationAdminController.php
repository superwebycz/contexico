<?php

namespace App\Http\Controllers\Api;

use App\Audit\AuditLog;
use App\Enums\AuditEventType;
use App\Http\Controllers\Controller;
use App\Jobs\RecomputeSuggestions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class ClassificationAdminController extends Controller
{
    public function __construct(private readonly AuditLog $audit) {}

    public function recompute(Request $request): JsonResponse
    {
        $this->audit->recordClassification($request, AuditEventType::RecomputeRequested, 0);
        RecomputeSuggestions::dispatch();

        return response()->json(['data' => ['last' => Cache::get(RecomputeSuggestions::SUMMARY)]], 202);
    }
}
