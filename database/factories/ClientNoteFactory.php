<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\ClientNote;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ClientNote>
 */
class ClientNoteFactory extends Factory
{
    protected $model = ClientNote::class;

    public function definition(): array
    {
        return [
            'content' => $this->faker->paragraph(),
        ];
    }
}
