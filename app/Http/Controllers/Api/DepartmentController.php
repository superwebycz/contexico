<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ActiveFilterRequest;
use App\Http\Requests\Api\DepartmentRequest;
use App\Http\Resources\DepartmentResource;
use App\Models\Department;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class DepartmentController extends Controller
{
    public function index(ActiveFilterRequest $request): AnonymousResourceCollection
    {
        $active = $request->activeFilter();

        return DepartmentResource::collection(
            Department::query()->when($active !== null, fn ($query) => $query->where('active', $active))->orderBy('name')->orderBy('id')->get(),
        );
    }

    public function store(DepartmentRequest $request): JsonResponse
    {
        $department = Department::create(['active' => true, ...$request->validated()]);

        return (new DepartmentResource($department))->response()->setStatusCode(201);
    }

    public function update(DepartmentRequest $request, Department $department): DepartmentResource
    {
        $department->update($request->validated());

        return new DepartmentResource($department);
    }

    public function deactivate(Department $department): DepartmentResource
    {
        $department->update(['active' => false]);

        return new DepartmentResource($department);
    }
}
