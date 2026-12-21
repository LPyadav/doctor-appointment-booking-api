<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\StoreWalkInPatientRequest;
use App\Http\Resources\DoctorPatientResource;
use App\Http\Responses\ApiResponse;
use App\Models\User;
use App\Services\DoctorPatientService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class DoctorPatientController extends Controller
{
    public function __construct(
        private readonly DoctorPatientService $patients,
        private readonly ApiResponse $responses,
    ) {
    }

    public function index(Request $request, User $doctor): JsonResponse
    {
        Gate::authorize('managePatients', $doctor);
        $filters = $request->validate(['search' => ['sometimes', 'nullable', 'string', 'max:120']]);

        return $this->responses->success(DoctorPatientResource::collection(
            $this->patients->search($doctor, $filters['search'] ?? null),
        ));
    }

    public function store(StoreWalkInPatientRequest $request, User $doctor): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $patient = $this->patients->registerWalkIn(
            $actor,
            $doctor,
            $request->validated('name'),
            $request->validated('contact_email'),
        );

        return $this->responses->success(new DoctorPatientResource($patient), status: Response::HTTP_CREATED);
    }
}
