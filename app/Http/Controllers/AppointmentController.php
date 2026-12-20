<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\BookAppointmentRequest;
use App\Http\Requests\CancelAppointmentRequest;
use App\Http\Requests\RescheduleAppointmentRequest;
use App\Http\Resources\AppointmentResource;
use App\Http\Responses\ApiResponse;
use App\Models\Appointment;
use App\Models\User;
use App\Services\AppointmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class AppointmentController extends Controller
{
    public function __construct(
        private readonly AppointmentService $appointments,
        private readonly ApiResponse $responses,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        /** @var User $receptionist */
        $receptionist = $request->user();

        return $this->responses->success(AppointmentResource::collection(
            $this->appointments->listForReceptionist($receptionist),
        ));
    }

    public function show(Appointment $appointment): JsonResponse
    {
        return $this->responses->success(new AppointmentResource($appointment->load('slot')));
    }

    public function store(BookAppointmentRequest $request): JsonResponse
    {
        /** @var User $patient */
        $patient = $request->user();
        $appointment = $this->appointments->book(
            $patient,
            (int) $request->validated('doctor_slot_id'),
            $request->attendee(),
        );

        return $this->responses->success(new AppointmentResource($appointment), status: Response::HTTP_CREATED);
    }

    public function cancel(CancelAppointmentRequest $request, Appointment $appointment): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $cancelled = $this->appointments->cancel($actor, $appointment, $request->validated('reason'));

        return $this->responses->success(new AppointmentResource($cancelled));
    }

    public function reschedule(RescheduleAppointmentRequest $request, Appointment $appointment): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $rescheduled = $this->appointments->reschedule($actor, $appointment, (int) $request->validated('target_slot_id'));

        return $this->responses->success(new AppointmentResource($rescheduled));
    }
}
