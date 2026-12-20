<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\DoctorAvailabilityClosureRequest;
use App\Http\Requests\UpdateDatedAvailabilityRequest;
use App\Http\Requests\UpdateWeeklyAvailabilityRequest;
use App\Http\Resources\DoctorAvailabilityClosureResource;
use App\Http\Resources\DoctorAvailabilityResource;
use App\Http\Resources\DoctorWeeklyAvailabilityResource;
use App\Http\Responses\ApiResponse;
use App\Models\User;
use App\Services\DoctorAvailabilityClosureService;
use App\Services\DoctorAvailabilityService;
use App\Services\DoctorWeeklyAvailabilityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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
        $date = $request->validated('date');

        $availability = $this->availability->saveDatedWindow(
            $doctor,
            $date,
            $request->validated('start_time'),
            $request->validated('end_time'),
            (int) $request->validated('slot_duration_minutes'),
        );

        return $this->responses->success(new DoctorAvailabilityResource($availability, $date), status: Response::HTTP_OK);
    }

    public function listClosures(Request $request, DoctorAvailabilityClosureService $closures): JsonResponse
    {
        /** @var User $doctor */
        $doctor = $request->user();
        $savedClosures = $closures->listForDoctor($doctor);

        return $this->responses->success(DoctorAvailabilityClosureResource::collection($savedClosures));
    }

    public function closeDate(
        DoctorAvailabilityClosureRequest $request,
        DoctorAvailabilityClosureService $closures,
    ): JsonResponse {
        /** @var User $doctor */
        $doctor = $request->user();
        $closure = $closures->closeDate($doctor, $request->validated('date'));

        return $this->responses->success(
            new DoctorAvailabilityClosureResource($closure),
            status: $closure->wasRecentlyCreated ? Response::HTTP_CREATED : Response::HTTP_OK,
        );
    }

    public function reopenDate(
        DoctorAvailabilityClosureRequest $request,
        DoctorAvailabilityClosureService $closures,
    ): Response {
        /** @var User $doctor */
        $doctor = $request->user();
        $closures->reopenDate($doctor, $request->validated('date'));

        return $this->responses->noContent();
    }

    public function showWeekly(Request $request, DoctorWeeklyAvailabilityService $availability): JsonResponse
    {
        /** @var User $doctor */
        $doctor = $request->user();
        $schedule = $availability->getForDoctor($doctor);

        return $this->responses->success(new DoctorWeeklyAvailabilityResource($schedule), status: Response::HTTP_OK);
    }

    public function updateWeekly(
        UpdateWeeklyAvailabilityRequest $request,
        DoctorWeeklyAvailabilityService $availability,
    ): JsonResponse {
        /** @var User $doctor */
        $doctor = $request->user();
        $schedule = $availability->replace(
            $doctor,
            $request->validated('timezone'),
            (int) $request->validated('slot_duration_minutes', 60),
            $request->validated('days'),
        );

        return $this->responses->success(new DoctorWeeklyAvailabilityResource($schedule), status: Response::HTTP_OK);
    }
}
