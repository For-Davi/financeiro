<?php

namespace App\Providers;

use App\Actions\Fortify\ResetUserPassword;
use App\Http\Responses\NeutralPasswordResetLinkResponse;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;

/**
 * Login e redefinição de senha do painel web (Fase 6).
 *
 * Só o que o plano pede: entrar, sair e redefinir a senha. Cadastro aberto,
 * verificação de e-mail, duas etapas e passkeys ficam desligados em
 * `config/fortify.php` e sem tela. Quem cria usuários é o administrador (F6-04).
 */
class FortifyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // 🔒 Pedir o link de redefinição nunca diz se o e-mail tem conta (F6-03). O Fortify registra a resposta dele
        // antes (provider de pacote vem antes dos da aplicação), então esta vale por cima.
        $this->app->bind(FailedPasswordResetLinkRequestResponse::class, NeutralPasswordResetLinkResponse::class);
    }

    public function boot(): void
    {
        $this->configureViews();
        $this->configureAuthentication();
        $this->configurePasswordReset();
        $this->configureRateLimiting();
    }

    /** Quem grava a senha nova depois de o broker conferir e-mail e token (regras em `ResetUserPassword`). */
    private function configurePasswordReset(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
    }

    /**
     * 🔒 Quem pode entrar: e-mail e senha certos E conta não desativada.
     *
     * Falhou por qualquer motivo (e-mail que não existe, senha errada, conta desativada), a resposta é a mesma:
     * quem tenta de fora não descobre quais e-mails têm conta. Para o tempo de resposta também não denunciar, o
     * e-mail inexistente paga uma conta de hash do mesmo custo da conferência da senha.
     */
    private function configureAuthentication(): void
    {
        Fortify::authenticateUsing(function (Request $request): ?User {
            $email = $request->string(Fortify::username())->trim()->lower()->toString();
            $senha = $request->string('password')->toString();

            $user = User::query()->where('email', $email)->first();

            if ($user === null) {
                Hash::make($senha);

                return null;
            }

            if (! Hash::check($senha, $user->password)) {
                return null;
            }

            if ($user->isDisabled()) {
                // Só o id: o e-mail e a senha de quem tenta nunca vão para o log.
                Log::warning('painel.login_recusado', ['user_id' => $user->id, 'motivo' => 'desativado']);

                return null;
            }

            return $user;
        });
    }

    private function configureViews(): void
    {
        Fortify::loginView(fn (Request $request) => Inertia::render('auth/login', [
            'canResetPassword' => Features::enabled(Features::resetPasswords()),
            'status' => $request->session()->get('status'),
        ]));

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/forgot-password', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('auth/reset-password', [
            'email' => $request->email,
            'token' => $request->route('token'),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]));

        // O Fortify registra a tela "confirme sua senha" mesmo sem nada que a use; sem tela ela daria erro 500 (F6-10).
        Fortify::confirmPasswordView(fn () => redirect()->route('dashboard'));
    }

    /**
     * 🔒 Limite de tentativas de login: 5 por minuto para cada par e-mail + IP.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        // 🔒 Pedir o link e gravar a senha nova: 5 por minuto para cada IP (F6-03). Não entra o e-mail na chave de
        // propósito: assim o limite não diz nada sobre quem tem conta. O Fortify só deixa pôr middleware em TODAS as
        // rotas dele (`fortify.middleware`), então o limitador olha o nome da rota e deixa passar as outras.
        RateLimiter::for('password-reset', function (Request $request) {
            $rota = $request->route()?->getName();

            if (! in_array($rota, ['password.email', 'password.update'], true)) {
                return Limit::none();
            }

            return Limit::perMinute(5)->by($rota.'|'.$request->ip());
        });
    }
}
