<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\System\StartupServices;
use App\System\WorkerCount;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StartupServiceController extends Controller
{
    public function __construct(private readonly StartupServices $services) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => $this->services->overview()]);
    }

    public function update(Request $request, string $service): JsonResponse
    {
        abort_unless($this->services->has($service), 404);
        $data = $request->validate([
            'enabled' => ['required_without:extraction_workers', 'boolean:strict'],
            'extraction_workers' => ['sometimes', 'required', ...($this->services->definitions()[$service]['workers'] === null ? ['prohibited'] : [self::workerCount(...)])],
        ]);
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        if (array_key_exists('extraction_workers', $data)) {
            $this->services->setExtractionWorkers($request, $user, is_int($data['extraction_workers']) ? $data['extraction_workers'] : StartupServices::AUTOMATIC);
        }
        if (array_key_exists('enabled', $data)) {
            $this->services->set($request, $user, $service, (bool) $data['enabled']);
        }

        return $this->index();
    }

    /**
     * Automatic or a whole number from 1 to WorkerCount::MAX given as a JSON number ("2", 2.5 and null are refused).
     */
    private static function workerCount(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value !== StartupServices::AUTOMATIC && (! is_int($value) || $value < 1 || $value > WorkerCount::MAX)) {
            $fail(__('dms.settings.services.workers.invalid', ['max' => WorkerCount::MAX]));
        }
    }
}
