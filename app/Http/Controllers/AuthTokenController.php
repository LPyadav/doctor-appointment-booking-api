<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\LoginRequest;
use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;

class AuthTokenController extends Controller
{
    public function store(LoginRequest $request): JsonResponse
    {
        /** @var SessionGuard $guard */
        $guard = Auth::guard('web');
        $credentialsAreValid = $guard->validate($request->validated());
        $user = $guard->getLastAttempted();

        if (!$credentialsAreValid || !$user instanceof User) {
            throw new AuthenticationException('Invalid email or password.');
        }

        $expiresAt = now()->addDay();
        $token = $user->createToken('appointment-api', expiresAt: $expiresAt);

        return response()->json([
            'data' => [
                'token' => $token->plainTextToken,
                'token_type' => 'Bearer',
                'expires_at' => $expiresAt->toIso8601String(),
            ],
        ])->header('Cache-Control', 'no-store');
    }

    public function destroy(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        /** @var PersonalAccessToken $token */
        $token = $user->currentAccessToken();
        $token->delete();

        return response()->noContent();
    }
}
