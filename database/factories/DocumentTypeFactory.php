<?php

namespace Database\Factories;

use App\Models\DocumentType;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DocumentType>
 */
class DocumentTypeFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => strtoupper(fake()->unique()->lexify('???')),
            'name' => ucwords(fake()->unique()->words(2, true)),
            'is_active' => true,
            'position' => 0,
        ];
    }

    public function retired(): static
    {
        return $this->state(fn (): array => ['is_active' => false]);
    }
}
