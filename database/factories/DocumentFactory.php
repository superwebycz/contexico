<?php

namespace Database\Factories;

use App\Enums\DocumentStatus;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Document>
 */
class DocumentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'document_type_id' => DocumentType::factory(),
            'type_version' => 1,
            'department_id' => Department::factory(),
            'name' => fake()->sentence(3),
            'status' => DocumentStatus::Draft->value,
            'metadata' => [],
            'created_by' => User::factory(),
        ];
    }

    public function ownedBy(User $user): static
    {
        return $this->state(fn (array $attributes) => ['created_by' => $user->id]);
    }
}
