<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test users. tenant_id is filled automatically from the current brand, so a
 * factory must be used inside TenantContext::run('acme', ...) or a request.
 *
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    public function definition(): array
    {
        return [
            'role' => User::ROLE_PLAYER,
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'preferred_language' => 'en',
            'password' => null,
        ];
    }

    public function staff(): static
    {
        return $this->state(fn () => ['role' => User::ROLE_STAFF]);
    }
}
