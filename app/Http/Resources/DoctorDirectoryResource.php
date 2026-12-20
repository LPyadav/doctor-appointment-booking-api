<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin User */
class DoctorDirectoryResource extends JsonResource
{
    /** @return array{id: int, name: string, timezone: string} */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'timezone' => $this->weeklyAvailability?->timezone ?? 'UTC',
        ];
    }
}
