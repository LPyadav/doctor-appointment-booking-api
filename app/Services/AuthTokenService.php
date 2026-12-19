<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\InvalidCredentialsException;
use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Laravel\Sanctum\NewAccessToken;
use Laravel\Sanctum\PersonalAccessToken;
use SensitiveParameter;

final class AuthTokenService
{
    private const int TOKEN_LIFETIME_HOURS = 24;

    public function __construct(private readonly AuthFactory $auth)
    {
    }

    public function issueForCredentials(string $email, #[SensitiveParameter] string $password): NewAccessToken
    {
        /** @var SessionGuard $guard */
        $guard = $this->auth->guard('web');
        $credentialsAreValid = $guard->validate(['email' => $email, 'password' => $password]);
        $user = $guard->getLastAttempted();

        if (!$credentialsAreValid || !$user instanceof User) {
            throw new InvalidCredentialsException();
        }

        return $user->createToken('appointment-api', expiresAt: now()->addHours(self::TOKEN_LIFETIME_HOURS));
    }

    public function revokeCurrentToken(User $user): void
    {
        $token = $user->currentAccessToken();

        if (!$token instanceof PersonalAccessToken) {
            throw new AuthenticationException();
        }

        $token->delete();
    }
}
