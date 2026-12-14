<?php

namespace App\Http\Requests\Users;

use App\Models\User;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Criar uma conta: nome, e-mail (único), papel e senha. A senha segue a política do painel (`Password::defaults()`:
 * 12+ caracteres, com letra e número) e precisa de confirmação.
 */
class StoreUserRequest extends UserFormRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            ...$this->nameAndRoleRules(),
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique(User::class)],
            'password' => ['required', 'string', Password::defaults(), 'confirmed'],
        ];
    }
}
