<?php

namespace App\Actions\Users;

use App\Domain\Actions\UserChange;
use App\Domain\Enums\AuditAction;
use App\Domain\Enums\Role;
use App\Domain\Services\AuditRecorder;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * O administrador edita nome, e-mail e papel de uma conta e, se quiser, define uma senha nova. A validação dos
 * campos é do `UpdateUserRequest`; aqui ficam as regras que dependem de quem pede e de quem mais é administrador:
 *
 * - 🔒 ninguém tira o próprio papel de administrador (peça a outro);
 * - 🔒 a última conta de administrador ativa não vira `viewer` (veja {@see ActiveAdmins});
 * - 🔒 senha nova encerra as sessões e o "manter conectado" da conta, menos a sessão de quem acabou de trocar a
 *   PRÓPRIA senha (`$manterSessao`), para não se expulsar da própria tela;
 * - 🔒 senha ou e-mail novos anulam o link de "esqueci a senha" pedido antes (o Laravel só o apaga quando é usado).
 */
class UpdateUser
{
    public function __construct(
        private ActiveAdmins $admins,
        private RevokeSessions $sessoes,
        private AuditRecorder $audit,
    ) {}

    /**
     * @param  array{name: string, email: string, role: string, password?: string|null}  $data
     * @param  string|null  $manterSessao  id da sessão que não cai (só quando `$target` é quem está logado)
     *
     * @throws ValidationException
     */
    public function handle(User $actor, User $target, array $data, ?string $manterSessao = null): void
    {
        $papelNovo = Role::from($data['role']);
        $senha = $data['password'] ?? null;
        $trocaSenha = is_string($senha) && $senha !== '';

        $papelAntes = DB::transaction(function () use ($actor, $target, $data, $papelNovo, $senha, $trocaSenha, $manterSessao): Role {
            $admins = $this->admins->lock();
            $this->admins->assertActor($actor, $admins);

            // Relido com trava: o model da requisição pode ter ficado velho.
            $target = User::query()->lockForUpdate()->findOrFail($target->getKey());
            $papelAntes = $target->role;

            if ($papelAntes === Role::Admin && $papelNovo !== Role::Admin) {
                // Mesma ordem do `DisableUser`: a "última conta" explica melhor quando é a dele mesmo.
                if ($this->admins->isLast($target, $admins)) {
                    throw ValidationException::withMessages(['role' => __('users.last_admin')]);
                }

                if ($target->is($actor)) {
                    throw ValidationException::withMessages(['role' => __('users.cannot_demote_self')]);
                }
            }

            // Como a conta estava: o link de redefinição é guardado pelo e-mail de antes.
            $comoEstava = clone $target;
            $antes = UserChange::snapshot($target);

            $target->fill(['name' => $data['name'], 'email' => $data['email']]);
            $target->forceFill(['role' => $papelNovo]);

            if ($trocaSenha) {
                $target->forceFill(['password' => $senha, 'remember_token' => Str::random(60)]);
            }

            $target->save();

            if ($trocaSenha) {
                $this->sessoes->handle($target, $manterSessao);
            }

            if ($trocaSenha || $target->wasChanged('email')) {
                Password::deleteToken($comoEstava);
            }

            // Salvar sem mudar nada não entra no histórico.
            if ($trocaSenha || UserChange::snapshot($target) !== $antes) {
                $this->audit->recordPanel((int) $actor->getKey(), AuditAction::Update, [
                    UserChange::between($antes, $target, $trocaSenha),
                ]);
            }

            return $papelAntes;
        });

        // 🔒 Só ids, papéis e um sim/não: nunca e-mail, nome nem senha no log.
        Log::info('painel.usuario_alterado', [
            'id' => $target->getKey(),
            'por' => $actor->getKey(),
            'papel_antes' => $papelAntes->value,
            'papel_depois' => $papelNovo->value,
            'senha_trocada' => $trocaSenha,
        ]);
    }
}
