<?php

namespace Database\Seeders;

use App\Domain\Enums\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use RuntimeException;

/**
 * Cria o primeiro administrador do painel (F6-02): `php artisan db:seed --class=AdminUserSeeder`.
 *
 * 🔒 Nome, e-mail e senha vêm do .env (`FINANCEIRO_ADMIN_*`, via config): o repositório é público, então nada disto
 * pode estar no código. Idempotente: se já existe um usuário com esse e-mail, **não muda nada** (nem a senha); rodar
 * de novo é seguro. Faltou e-mail ou senha, ou algum é inválido, **não cria ninguém** e para com um erro claro.
 * A senha nunca é impressa nem gravada em log, e o erro cita só o nome do campo, nunca o valor.
 */
class AdminUserSeeder extends Seeder
{
    public function run(): void
    {
        $dados = [
            'name' => trim((string) config('financeiro.panel.admin.name')),
            'email' => mb_strtolower(trim((string) config('financeiro.panel.admin.email'))),
            'password' => (string) config('financeiro.panel.admin.password'),
        ];

        $existente = $dados['email'] === '' ? null : User::query()->where('email', $dados['email'])->first();

        // Conta que já existe vale antes de qualquer outra conferência: depois da primeira vez o Carlos apaga a senha
        // do .env (como o aviso pede), e rodar o seeder de novo não pode falhar por causa disso.
        if ($existente !== null) {
            $this->avisarSeNaoServeParaEntrar($existente);
            $this->command?->info('Já existe um usuário com esse e-mail: nada foi alterado.');

            return;
        }

        $this->conferir($dados);

        $admin = new User($dados);
        $admin->forceFill(['role' => Role::Admin])->save();

        $this->command?->info('Administrador criado. Para entrar, use o e-mail e a senha do .env; depois apague FINANCEIRO_ADMIN_PASSWORD de lá.');
    }

    /**
     * @param  array{name: string, email: string, password: string}  $dados
     */
    private function conferir(array $dados): void
    {
        $validador = Validator::make($dados, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email:rfc', 'max:255'],
            'password' => ['required', 'string', Password::defaults()],
        ], [], [
            'name' => 'FINANCEIRO_ADMIN_NAME',
            'email' => 'FINANCEIRO_ADMIN_EMAIL',
            'password' => 'FINANCEIRO_ADMIN_PASSWORD',
        ]);

        if ($validador->fails()) {
            // Monta a exceção aqui, sem passar o valor da senha adiante: o rastro de uma exceção de validação
            // carregaria os dados (e a senha) até o log.
            throw new RuntimeException(
                'Administrador não criado, confira o .env: '.implode(' ', $validador->errors()->all()),
            );
        }
    }

    /** Se o e-mail do .env é de uma conta que não entra (desativada, ou só consulta), o dono precisa saber. */
    private function avisarSeNaoServeParaEntrar(User $existente): void
    {
        if ($existente->isDisabled()) {
            $this->command?->warn('Atenção: essa conta está desativada e não consegue entrar.');
        } elseif (! $existente->isAdmin()) {
            $this->command?->warn('Atenção: essa conta existe, mas não é de administrador. O seeder não muda papel de ninguém.');
        }
    }
}
