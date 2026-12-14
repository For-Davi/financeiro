<?php

namespace App\Actions\Users;

use App\Domain\Actions\UserChange;
use App\Domain\Enums\AuditAction;
use App\Domain\Services\AuditRecorder;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * O administrador desativa uma conta (usuário nunca é apagado). Regras:
 *
 * - 🔒 ninguém desativa a si mesmo;
 * - 🔒 a última conta de administrador ativa não é desativada (veja {@see ActiveAdmins});
 * - a conta perde as sessões abertas e o "manter conectado" na hora (o middleware `active` também a barraria na
 *   próxima requisição, mas assim não sobra sessão velha no banco);
 * - 🔒 o link de "esqueci a senha" pedido antes é apagado, para não voltar a valer numa reativação.
 *
 * Desativar uma conta que já está desativada não faz nada (dois cliques seguidos não dão erro).
 */
class DisableUser
{
    public function __construct(
        private ActiveAdmins $admins,
        private RevokeSessions $sessoes,
        private AuditRecorder $audit,
    ) {}

    /** @throws ValidationException */
    public function handle(User $actor, User $target): void
    {
        $desativou = DB::transaction(function () use ($actor, $target): bool {
            $admins = $this->admins->lock();
            $this->admins->assertActor($actor, $admins);

            // Relido com trava: o model da requisição pode ter ficado velho.
            $target = User::query()->lockForUpdate()->findOrFail($target->getKey());

            if ($target->isDisabled()) {
                return false;
            }

            // A da "última conta" vem antes: quem pede já é um administrador ativo, então o único jeito de a conta
            // ser a última é ser a dele mesmo, e esta mensagem explica melhor que a de "a si mesmo".
            if ($this->admins->isLast($target, $admins)) {
                throw ValidationException::withMessages(['user' => __('users.last_admin')]);
            }

            if ($target->is($actor)) {
                throw ValidationException::withMessages(['user' => __('users.cannot_disable_self')]);
            }

            $antes = UserChange::snapshot($target);

            $target->forceFill(['disabled_at' => now(), 'remember_token' => Str::random(60)])->save();
            $this->sessoes->handle($target);
            Password::deleteToken($target);
            $this->audit->recordPanel((int) $actor->getKey(), AuditAction::Disable, [UserChange::between($antes, $target)]);

            return true;
        });

        if ($desativou) {
            Log::info('painel.usuario_desativado', ['id' => $target->getKey(), 'por' => $actor->getKey()]);
        }
    }
}
