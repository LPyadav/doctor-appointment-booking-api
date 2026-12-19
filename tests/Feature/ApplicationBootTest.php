<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

class ApplicationBootTest extends TestCase
{
    public function test_the_health_endpoint_reports_the_application_is_running(): void
    {
        $this->get('/up')->assertOk();
    }

    public function test_an_unknown_api_route_renders_a_json_not_found_response(): void
    {
        $this->get('/api/nonexistent')
            ->assertNotFound()
            ->assertJsonStructure(['message']);
    }
}
