<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\InvalidCredentialsException;
use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Support\Facades\DB;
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

        if (!$credentialsAreValid || !$user instanceof User || $user->walk_in_doctor_id !== null) {
            throw new InvalidCredentialsException();
        }

        return DB::transaction(static function () use ($user): NewAccessToken {
            // Updating the dedicated guard serializes issuance without locking the doctor's schedule.
            DB::table('token_issuance_locks')->upsert(['user_id' => $user->getKey()], ['user_id'], ['user_id']);
            $token = $user->createToken('appointment-api', expiresAt: now()->addHours(self::TOKEN_LIFETIME_HOURS));
            $limit = max(1, (int) config('sanctum.appointment_token_limit', 10));
            $retained = $user->tokens()->where('name', 'appointment-api')->latest('id')->limit($limit)->pluck('id');
            $user->tokens()->where('name', 'appointment-api')->whereNotIn('id', $retained)->delete();

            return $token;
        }, attempts: 3);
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
