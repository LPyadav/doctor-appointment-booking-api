<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\UpdateDatedAvailabilityRequest;
use App\Http\Resources\DoctorAvailabilityResource;
use App\Http\Responses\ApiResponse;
use App\Models\User;
use App\Services\DoctorAvailabilityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class DoctorAvailabilityController extends Controller
{
    public function __construct(
        private readonly DoctorAvailabilityService $availability,
        private readonly ApiResponse $responses,
    ) {
    }

    public function update(UpdateDatedAvailabilityRequest $request): JsonResponse
    {
        /** @var User $doctor */
        $doctor = $request->user();

        $availability = $this->availability->saveDatedWindow(
            $doctor,
            $request->startsAt(),
            $request->endsAt(),
            (int) $request->validated('slot_duration_minutes'),
        );

        return $this->responses->success(new DoctorAvailabilityResource($availability), status: Response::HTTP_OK);
    }
}
