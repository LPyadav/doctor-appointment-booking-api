<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

class ApiErrorResponseTest extends TestCase
{
    public function test_unknown_api_routes_return_problem_details_without_an_accept_header(): void
    {
        $this->get('/api/unknown-route')
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('type', 'about:blank')
            ->assertJsonPath('title', 'Not Found')
            ->assertJsonPath('status', 404)
            ->assertJsonStructure(['detail', 'message']);
    }

    public function test_method_not_allowed_keeps_the_allow_header(): void
    {
        $this->getJson('/api/login')
            ->assertMethodNotAllowed()
            ->assertHeader('Allow', 'POST')
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('status', 405);
    }

    public function test_unexpected_errors_are_reported_without_exposing_debug_details(): void
    {
        config(['app.debug' => true]);
        Exceptions::fake();
        Route::get('/api/test-failure', static function (): never {
            throw new RuntimeException('Internal diagnostic details.');
        });

        $this->getJson('/api/test-failure')
            ->assertInternalServerError()
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertExactJson([
                'type' => 'about:blank',
                'title' => 'Internal Server Error',
                'status' => 500,
                'detail' => 'Server Error',
                'message' => 'Server Error',
            ]);

        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_errors_outside_api_routes_keep_the_framework_response(): void
    {
        $this->getJson('/unknown-route')
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonMissingPath('type');
    }
}
