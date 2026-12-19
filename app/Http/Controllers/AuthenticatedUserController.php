<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Resources\UserResource;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuthenticatedUserController extends Controller
{
    public function __construct(private readonly ApiResponse $responses)
    {
    }

    public function __invoke(Request $request): JsonResponse
    {
        return $this->responses->success(new UserResource($request->user()));
    }
}
