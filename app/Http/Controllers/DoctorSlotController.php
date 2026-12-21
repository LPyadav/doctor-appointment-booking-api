<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Http\Requests\ListDoctorSlotsRequest;
use App\Http\Resources\DoctorSlotResource;
use App\Http\Responses\ApiResponse;
use App\Models\User;
use App\Services\DoctorAvailabilityService;
use Illuminate\Http\JsonResponse;

class DoctorSlotController extends Controller
{
    public function __construct(
        private readonly DoctorAvailabilityService $availability,
        private readonly ApiResponse $responses,
    ) {
    }

    public function index(ListDoctorSlotsRequest $request, User $doctor): JsonResponse
    {
        abort_unless($doctor->role === UserRole::Doctor, 404);

        $slots = $this->availability->listBookableSlots($doctor, $request->requestedDate());

        return $this->responses->success(DoctorSlotResource::collection($slots), message: 'Available slots retrieved.');
    }
}
