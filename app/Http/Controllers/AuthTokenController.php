<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\LoginRequest;
use App\Models\User;
use App\Services\AuthTokenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class AuthTokenController extends Controller
{
    public function __construct(private readonly AuthTokenService $tokens)
    {
    }

    public function store(LoginRequest $request): JsonResponse
    {
        $credentials = $request->validated();
        $issuedToken = $this->tokens->issueForCredentials($credentials['email'], $credentials['password']);

        return response()->json([
            'data' => [
                'token' => $issuedToken->plainTextToken,
                'token_type' => 'Bearer',
                'expires_at' => $issuedToken->accessToken->expires_at->toIso8601String(),
            ],
        ])->header('Cache-Control', 'no-store');
    }

    public function destroy(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        $this->tokens->revokeCurrentToken($user);

        return response()->noContent();
    }
}
