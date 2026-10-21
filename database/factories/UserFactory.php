<?php

namespace Database\Factories;

use App\Enums\ClinicRole;
use App\Models\Clinic;
use App\Models\ProfessionalProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    /**
     * Papel na clínica e perfil profissional; deixa o team do Spatie apontado para a clínica.
     */
    public function professional(Clinic|string $clinic, ClinicRole $role = ClinicRole::Professional): static
    {
        $clinicId = $clinic instanceof Clinic ? $clinic->id : $clinic;

        return $this
            ->state(fn (): array => ['clinic_id' => $clinicId])
            ->afterCreating(function (User $user) use ($clinicId, $role): void {
                app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);
                $user->assignRole($role);

                ProfessionalProfile::factory()->create(['user_id' => $user->id, 'clinic_id' => $clinicId]);
            });
    }
}
