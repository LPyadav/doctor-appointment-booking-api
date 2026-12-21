<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Http\Resources\DoctorDirectoryResource;
use App\Http\Responses\ApiResponse;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DoctorDirectoryController extends Controller
{
    public function __construct(private readonly ApiResponse $responses)
    {
    }

    public function index(Request $request): JsonResponse
    {
        /** @var User $viewer */
        $viewer = $request->user();
        $doctors = User::query()->where('role', UserRole::Doctor)->with('weeklyAvailability:id,doctor_id,timezone');

        match ($viewer->role) {
            UserRole::Doctor => $doctors->whereKey($viewer->getKey()),
            UserRole::Receptionist => $doctors->whereHas(
                'receptionists',
                static fn (Builder $receptionists): Builder => $receptionists->whereKey($viewer->getKey()),
            ),
            UserRole::Patient => $doctors,
            default => $doctors->whereKey([]),
        };

        return $this->responses->success(DoctorDirectoryResource::collection($doctors->orderBy('id')->paginate(50)));
    }
}
