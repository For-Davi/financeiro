<?php

namespace App\Actions\Users;

use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * O administrador reativa uma conta desativada. Não há regra de limite: reativar nunca deixa o painel sem
 * administrador. A senha e o papel ficam como estavam. Reativar uma conta que já está ativa não faz nada.
 */
class EnableUser
{
    public function handle(User $actor, User $target): void
    {
        if (! $target->isDisabled()) {
            return;
        }

        $target->forceFill(['disabled_at' => null])->save();

        Log::info('painel.usuario_reativado', ['id' => $target->getKey(), 'por' => $actor->getKey()]);
    }
}
