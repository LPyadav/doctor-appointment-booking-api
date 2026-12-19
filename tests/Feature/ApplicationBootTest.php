<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ApplicationBootTest extends TestCase
{
    public function test_the_health_endpoint_reports_the_application_is_running(): void
    {
        $this->get('/up')->assertOk();
    }

    #[DataProvider('unknownApiPaths')]
    public function test_unknown_api_routes_return_json_errors(string $path): void
    {
        $this->get($path)
            ->assertNotFound()
            ->assertJsonStructure(['message']);
    }

    /** @return array<string, array{string}> */
    public static function unknownApiPaths(): array
    {
        return [
            'API root' => ['/api'],
            'unknown endpoint' => ['/api/nonexistent'],
        ];
    }
}
