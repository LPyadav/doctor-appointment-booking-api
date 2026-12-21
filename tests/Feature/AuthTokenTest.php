<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AuthTokenTest extends TestCase
{
    use LazilyRefreshDatabase;

    #[DataProvider('demoAccounts')]
    public function test_a_seeded_user_can_sign_in_and_view_their_account(string $email, UserRole $role): void
    {
        $this->seed();
        $user = User::query()->where('email', $email)->sole();

        $login = $this->postJson('/api/login', [
            'email' => $email,
            'password' => 'appointment-demo-password',
        ])->assertOk()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonPath('status', 200)
            ->assertJsonPath('message', 'Signed in.')
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertExactJsonStructure(['status', 'message', 'data' => ['token', 'token_type', 'expires_at']]);

        self::assertStringContainsString('no-store', $login->headers->get('Cache-Control', ''));

        $this->getJson('/api/me', ['Authorization' => 'Bearer '.$login->json('data.token')])
            ->assertOk()
            ->assertExactJson([
                'status' => 200,
                'message' => 'OK',
                'data' => [
                    'id' => $user->getKey(),
                    'name' => $user->name,
                    'email' => $email,
                    'role' => $role->value,
                ],
            ]);
    }

    /** @return array<string, array{string, UserRole}> */
    public static function demoAccounts(): array
    {
        return [
            'doctor' => ['doctor@appointments.test', UserRole::Doctor],
            'patient' => ['patient@appointments.test', UserRole::Patient],
        ];
    }

    public function test_invalid_credentials_return_the_same_json_error_without_an_accept_header(): void
    {
        $user = User::factory()->create();
        $detail = 'Invalid email or password.';

        foreach ([$user->email, 'unknown@appointments.test'] as $email) {
            $this->post('/api/login', ['email' => $email, 'password' => 'incorrect'])
                ->assertUnauthorized()
                ->assertHeader('Content-Type', 'application/problem+json')
                ->assertExactJson([
                    'type' => 'about:blank',
                    'title' => 'Unauthorized',
                    'status' => 401,
                    'detail' => $detail,
                    'message' => $detail,
                ]);
        }

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_login_validates_the_credentials_payload(): void
    {
        $this->postJson('/api/login', ['email' => 'not-an-email'])
            ->assertUnprocessable()
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('status', 422)
            ->assertExactJsonStructure(['type', 'title', 'status', 'detail', 'message', 'errors' => ['email', 'password']])
            ->assertJsonValidationErrors(['email', 'password']);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_login_requests_are_rate_limited(): void
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->postJson('/api/login')->assertUnprocessable();
        }

        $this->postJson('/api/login')
            ->assertTooManyRequests()
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('status', 429)
            ->assertHeader('Retry-After');
    }

    public function test_login_is_rate_limited_for_the_same_account_across_different_addresses(): void
    {
        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => "192.0.2.{$attempt}"])
                ->postJson('/api/login', ['email' => 'patient@example.test', 'password' => 'incorrect'])
                ->assertUnauthorized();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.11'])
            ->postJson('/api/login', ['email' => 'PATIENT@example.test', 'password' => 'incorrect'])
            ->assertTooManyRequests();
    }

    public function test_signing_in_past_the_token_limit_revokes_the_oldest_api_token(): void
    {
        config(['sanctum.appointment_token_limit' => 2]);
        $user = User::factory()->create();
        $credentials = ['email' => $user->email, 'password' => 'password'];
        $first = $this->postJson('/api/login', $credentials)->assertOk()->json('data.token');
        $this->postJson('/api/login', $credentials)->assertOk();
        $latest = $this->postJson('/api/login', $credentials)->assertOk()->json('data.token');

        $this->assertDatabaseCount('personal_access_tokens', 2);
        $this->getJson('/api/me', ['Authorization' => "Bearer {$first}"])->assertUnauthorized();
        Auth::forgetGuards();
        $this->getJson('/api/me', ['Authorization' => "Bearer {$latest}"])->assertOk()->assertJsonPath('data.id', $user->id);
    }

    /** @param array<string, string> $headers */
    #[DataProvider('unauthenticatedHeaders')]
    public function test_protected_routes_require_a_valid_bearer_token(array $headers): void
    {
        $this->get('/api/me', $headers)->assertUnauthorized();
        $this->post('/api/logout', [], $headers)->assertUnauthorized();
    }

    /** @return array<string, array{array<string, string>}> */
    public static function unauthenticatedHeaders(): array
    {
        return [
            'missing token' => [[]],
            'invalid token' => [['Authorization' => 'Bearer invalid-token']],
        ];
    }

    public function test_a_web_session_does_not_grant_api_access(): void
    {
        $this->actingAs(User::factory()->create(), 'web');

        $this->getJson('/api/me')->assertUnauthorized();
    }

    public function test_a_login_token_expires_after_twenty_four_hours(): void
    {
        $this->freezeTime();
        $user = User::factory()->create();
        $expiresAt = now()->addDay();

        $login = $this->postJson('/api/login', ['email' => $user->email, 'password' => 'password'])
            ->assertOk()
            ->assertJsonPath('data.expires_at', $expiresAt->toIso8601String());

        $this->travelTo($expiresAt->copy()->addSecond());

        $this->getJson('/api/me', ['Authorization' => 'Bearer '.$login->json('data.token')])
            ->assertUnauthorized();
    }

    public function test_logout_revokes_only_the_token_used_for_the_request(): void
    {
        $user = User::factory()->create();
        $currentToken = $user->createToken('current');
        $otherToken = $user->createToken('other');
        $currentHeaders = ['Authorization' => 'Bearer '.$currentToken->plainTextToken];

        $this->postJson('/api/logout', [], $currentHeaders)->assertNoContent();

        $this->assertModelMissing($currentToken->accessToken);
        $this->assertModelExists($otherToken->accessToken);

        Auth::forgetGuards();

        $this->getJson('/api/me', $currentHeaders)->assertUnauthorized();
        $this->getJson('/api/me', ['Authorization' => 'Bearer '.$otherToken->plainTextToken])
            ->assertOk()
            ->assertJsonPath('data.id', $user->getKey());
    }
}
