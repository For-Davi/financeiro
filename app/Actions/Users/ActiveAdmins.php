<?php

namespace App\Actions\Users;

use App\Domain\Enums\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/**
 * 🔒 A regra "o painel nunca fica sem administrador ativo" (F6-04).
 *
 * Quem desativa ou rebaixa uma conta roda isto DENTRO de uma transação: `lock()` trava as linhas dos administradores
 * ativos, então dois administradores que se desativam ao mesmo tempo não passam juntos (o segundo espera, relê a
 * lista e descobre que já não é administrador ativo). Pelo navegador a regra "não mexer na própria conta" já impede
 * o caso comum; esta é a rede de segurança para a corrida e para qualquer código futuro que chame as ações.
 */
final class ActiveAdmins
{
    /**
     * Trava e devolve as contas de administrador ativas. A ordem fixa por `id` evita impasse entre duas transações.
     *
     * @return Collection<int, User>
     */
    public function lock(): Collection
    {
        return User::query()
            ->active()
            ->where('role', Role::Admin)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * Quem pede a mudança precisa ser, AGORA, um administrador ativo (o model que veio da requisição pode estar velho:
     * outro administrador pode tê-lo desativado há um instante). Se não for, é 403, como no middleware.
     *
     * @param  Collection<int, User>  $admins
     */
    public function assertActor(User $actor, Collection $admins): void
    {
        abort_unless($admins->contains('id', $actor->getKey()), 403);
    }

    /**
     * Esta conta é a única administradora ativa?
     *
     * @param  Collection<int, User>  $admins
     */
    public function isLast(User $target, Collection $admins): bool
    {
        return $admins->count() === 1 && $admins->contains('id', $target->getKey());
    }
}
