<?php

namespace App\Actions\Users;

use App\Domain\Actions\UserChange;
use App\Domain\Enums\AuditAction;
use App\Domain\Services\AuditRecorder;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * O administrador reativa uma conta desativada. Não há regra de limite: reativar nunca deixa o painel sem
 * administrador. A senha e o papel ficam como estavam. Reativar uma conta que já está ativa não faz nada.
 */
class EnableUser
{
    public function __construct(private AuditRecorder $audit) {}

    public function handle(User $actor, User $target): void
    {
        $reativou = DB::transaction(function () use ($actor, $target): bool {
            // Relido com trava: dois cliques ao mesmo tempo não registram duas reativações.
            $target = User::query()->lockForUpdate()->findOrFail($target->getKey());

            if (! $target->isDisabled()) {
                return false;
            }

            $antes = UserChange::snapshot($target);
            $target->forceFill(['disabled_at' => null])->save();
            $this->audit->recordPanel((int) $actor->getKey(), AuditAction::Enable, [UserChange::between($antes, $target)]);

            return true;
        });

        if ($reativou) {
            Log::info('painel.usuario_reativado', ['id' => $target->getKey(), 'por' => $actor->getKey()]);
        }
    }
}
