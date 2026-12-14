<?php

namespace App\Http\Requests\Users;

use App\Domain\Enums\Role;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * O que criar e editar usuário têm em comum. Quem pode chamar é decidido na ROTA (`role:admin`, em `routes/web.php`;
 * um teste confere que toda rota de usuários o tem), por isso estas classes não repetem a autorização.
 */
abstract class UserFormRequest extends FormRequest
{
    /** O e-mail é o login: validado (e gravado) sem espaços nas pontas e em minúsculas. */
    protected function prepareForValidation(): void
    {
        $email = $this->input('email');

        if (is_string($email)) {
            $this->merge(['email' => Str::lower(trim($email))]);
        }
    }

    /** @return array<string, list<mixed>> */
    protected function nameAndRoleRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'role' => ['required', Rule::enum(Role::class)],
        ];
    }
}
