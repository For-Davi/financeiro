<?php

namespace App\Actions\Fortify;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

/**
 * 🔒 Grava a senha nova de quem abriu um link de redefinição válido (F6-03).
 *
 * O Fortify só chama isto DEPOIS de o `PasswordBroker` conferir e-mail e token (que vale 60 minutos e só serve uma
 * vez: o broker o apaga quando esta ação termina sem erro). Aqui ficam as três regras que são nossas:
 *
 * - conta desativada não redefine, com a MESMA mensagem de link inválido (nada denuncia que a conta existe);
 * - a senha nova segue a política do painel (`Password::defaults()`: 12+ caracteres, com letra e número);
 * - quem estava logado com a senha antiga é desconectado em todos os aparelhos (apaga as sessões do usuário).
 *
 * O `remember_token` é trocado e o evento `PasswordReset` disparado pelo `CompletePasswordReset` do Fortify.
 */
class ResetUserPassword implements ResetsUserPasswords
{
    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function reset(User $user, array $input): void
    {
        if ($user->isDisabled()) {
            throw ValidationException::withMessages(['email' => __('passwords.token')]);
        }

        Validator::make($input, [
            'password' => ['required', 'string', Password::defaults(), 'confirmed'],
        ])->validate();

        $user->forceFill(['password' => $input['password']])->save();

        $this->encerrarSessoes($user);
    }

    /**
     * Quem roubou a sessão (ou esqueceu um navegador aberto) perde o acesso junto com a senha antiga. Só faz efeito
     * com `SESSION_DRIVER=database` (o do painel, F6-01); com outro driver não há tabela com `user_id` para limpar.
     */
    private function encerrarSessoes(User $user): void
    {
        DB::connection(config('session.connection'))
            ->table(config('session.table', 'sessions'))
            ->where('user_id', $user->getKey())
            ->delete();
    }
}
