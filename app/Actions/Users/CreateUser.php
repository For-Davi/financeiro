<?php

namespace App\Actions\Users;

use App\Domain\Enums\Role;
use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * O administrador cria uma conta já com senha (não existe cadastro aberto). A validação (e-mail único, política de
 * senha, papel válido) é do `StoreUserRequest`; aqui só se grava.
 *
 * `role` fica fora do `$fillable` do model de propósito (veja `User`): é este `forceFill` que decide o papel.
 */
class CreateUser
{
    /**
     * @param  array{name: string, email: string, password: string, role: string}  $data
     */
    public function handle(User $actor, array $data): User
    {
        $papel = Role::from($data['role']);

        $user = new User([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'],
        ]);

        $user->forceFill(['role' => $papel])->save();

        // 🔒 Só ids e papel: nunca e-mail nem senha no log.
        Log::info('painel.usuario_criado', ['id' => $user->getKey(), 'por' => $actor->getKey(), 'papel' => $papel->value]);

        return $user;
    }
}
