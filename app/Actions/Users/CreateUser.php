<?php

namespace App\Actions\Users;

use App\Domain\Actions\UserChange;
use App\Domain\Enums\AuditAction;
use App\Domain\Enums\Role;
use App\Domain\Services\AuditRecorder;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * O administrador cria uma conta já com senha (não existe cadastro aberto). A validação (e-mail único, política de
 * senha, papel válido) é do `StoreUserRequest`; aqui só se grava.
 *
 * `role` fica fora do `$fillable` do model de propósito (veja `User`): é este `forceFill` que decide o papel.
 */
class CreateUser
{
    public function __construct(private AuditRecorder $audit) {}

    /**
     * @param  array{name: string, email: string, password: string, role: string}  $data
     */
    public function handle(User $actor, array $data): User
    {
        $papel = Role::from($data['role']);

        // A conta e o registro dela no histórico ficam juntos: ou os dois, ou nenhum.
        $user = DB::transaction(function () use ($actor, $data, $papel): User {
            $user = new User([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => $data['password'],
            ]);

            $user->forceFill(['role' => $papel])->save();

            $this->audit->recordPanel((int) $actor->getKey(), AuditAction::Create, [UserChange::created($user)]);

            return $user;
        });

        // 🔒 Só ids e papel: nunca e-mail nem senha no log.
        Log::info('painel.usuario_criado', ['id' => $user->getKey(), 'por' => $actor->getKey(), 'papel' => $papel->value]);

        return $user;
    }
}
