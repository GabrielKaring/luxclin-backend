<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\PortalLinkRequestStatus;
use App\Models\Clinic;
use App\Models\PortalLinkRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;

/**
 * @extends Factory<PortalLinkRequest>
 */
class PortalLinkRequestFactory extends Factory
{
    protected $model = PortalLinkRequest::class;

    public function definition(): array
    {
        return [
            'clinic_id' => Clinic::factory(),
            'client_id' => User::factory(),
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'phone' => null,
            'password_hash' => Hash::make('Senha@Portal1'),
            'status' => PortalLinkRequestStatus::Pending,
            'decided_by' => null,
            'decided_at' => null,
        ];
    }
}
