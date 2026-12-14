<?php

namespace Database\Factories;

use App\Domain\Enums\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Usuário fictício do painel. O e-mail usa o domínio reservado `example.*` (o `safeEmail` do Faker) e a senha é
 * sempre {@see self::SENHA}, que só existe nos testes: nunca copie e-mail nem senha reais para cá.
 *
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /** Passa nas regras de senha do painel (12+ caracteres, letras e números). */
    public const SENHA = 'senha-forte-de-teste-1';

    public function definition(): array
    {
        return [
            'name' => fake()->firstName().' '.fake()->lastName(),
            'email' => fake()->unique()->safeEmail(),
            'password' => self::SENHA,
            'remember_token' => null,
        ];
    }

    public function admin(): static
    {
        return $this->state(['role' => Role::Admin]);
    }

    public function viewer(): static
    {
        return $this->state(['role' => Role::Viewer]);
    }

    public function disabled(): static
    {
        return $this->state(['disabled_at' => now()]);
    }
}
