<?php

namespace App\Http\Requests\Users;

use App\Models\User;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Editar uma conta. A senha é opcional: em branco, a senha continua a mesma; preenchida, segue a política do painel
 * e precisa de confirmação (a confirmação sozinha, sem senha, é erro: ninguém digita uma sem querer trocar a outra).
 */
class UpdateUserRequest extends UserFormRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            ...$this->nameAndRoleRules(),
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique(User::class)->ignore($this->route('user'))],
            'password' => ['nullable', 'required_with:password_confirmation', 'string', Password::defaults(), 'confirmed'],
        ];
    }
}
