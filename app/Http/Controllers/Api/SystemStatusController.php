<?php

namespace App\Http\Controllers\Api;

use App\Audit\AuditLog;
use App\Enums\AuditEventType;
use App\Http\Controllers\Controller;
use App\System\SystemStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SystemStatusController extends Controller
{
    public function __construct(private readonly SystemStatus $status, private readonly AuditLog $audit) {}

    public function show(): JsonResponse
    {
        return response()->json(['data' => $this->status->snapshot()]);
    }

    public function retryFailed(Request $request): JsonResponse
    {
        $count = $this->status->retryFailed();
        $this->audit->recordSystemAdmin($request, AuditEventType::SystemFailedJobsRetried, ['count' => $count]);

        return response()->json(['data' => ['retried' => $count, 'limit' => SystemStatus::RETRY_LIMIT]]);
    }
}
