<?php

namespace App\Actions\Users;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * 🔒 Desconecta uma pessoa de todos os aparelhos: apaga as linhas dela em `sessions`.
 *
 * Usado quando a senha muda (redefinição por e-mail, F6-03; troca feita pelo administrador, F6-04) e quando a conta
 * é desativada. Só faz efeito com `SESSION_DRIVER=database` (o do painel, F6-01); com outro driver não há tabela
 * com `user_id` para limpar. A conta desativada já é barrada pelo middleware `active` na próxima requisição; isto
 * só garante que nenhuma sessão antiga sobre.
 */
class RevokeSessions
{
    /**
     * @param  string|null  $exceptSessionId  sessão que NÃO deve cair (a de quem acabou de trocar a própria senha)
     */
    public function handle(User $user, ?string $exceptSessionId = null): void
    {
        DB::connection(config('session.connection'))
            ->table(config('session.table', 'sessions'))
            ->where('user_id', $user->getKey())
            ->when($exceptSessionId !== null, fn ($query) => $query->where('id', '!=', $exceptSessionId))
            ->delete();
    }
}
