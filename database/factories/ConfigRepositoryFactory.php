<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\ConfigRepository;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ConfigRepository>
 */
class ConfigRepositoryFactory extends Factory
{
    protected $model = ConfigRepository::class;

    public function definition(): array
    {
        return [
            'name' => fake()->unique()->words(2, true),
            'repo_url' => 'https://github.com/test-org/claude-config',
            'branch' => 'main',
            'token' => null,
            'is_default' => false,
        ];
    }

    public function default(): static
    {
        return $this->state(['is_default' => true]);
    }
}
