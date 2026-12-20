<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Resources\UserResource;
use App\Http\Responses\ApiResponse;
use App\Models\User;
use App\Services\DoctorReceptionistAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class DoctorReceptionistController extends Controller
{
    public function __construct(
        private readonly DoctorReceptionistAccessService $access,
        private readonly ApiResponse $responses,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        /** @var User $doctor */
        $doctor = $request->user();

        return $this->responses->success(UserResource::collection($this->access->listForDoctor($doctor)));
    }

    public function grant(Request $request, User $receptionist): Response
    {
        /** @var User $doctor */
        $doctor = $request->user();
        $this->access->grant($doctor, $receptionist);

        return $this->responses->noContent();
    }

    public function revoke(Request $request, User $receptionist): Response
    {
        /** @var User $doctor */
        $doctor = $request->user();
        $this->access->revoke($doctor, $receptionist);

        return $this->responses->noContent();
    }
}
