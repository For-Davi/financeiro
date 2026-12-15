<?php

namespace App\Providers;

use App\Ai\Eval\EvalStepRecorder;
use App\Ai\Usage\RecordLlmUsage;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Inertia\ExceptionResponse;
use Inertia\Inertia;
use Laravel\Ai\Events\StepCompleted;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Um só ouvinte do `ai:eval`: ele guarda o que viu entre o início e o fim de cada frase.
        $this->app->singleton(EvalStepRecorder::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Uso da IA (F3-08): uma linha em `llm_usage` por chamada à API do agente. Registrado à mão (não fica em
        // `app/Listeners`) para não depender da descoberta automática de eventos.
        Event::listen(StepCompleted::class, RecordLlmUsage::class);

        // Avaliação da IA (F3-09): só anota quando o `ai:eval` manda observar um agente; fora disso não faz nada.
        Event::listen(StepCompleted::class, EvalStepRecorder::class);

        // Regra de senha do painel (F6-02), a mesma no seeder, na redefinição (F6-03) e na tela de usuários (F6-04):
        // 12 caracteres ou mais, com letra e número. Comprimento pesa mais que símbolo esquisito. De propósito sem
        // `uncompromised()`: ele consulta um serviço externo a cada senha.
        Password::defaults(fn (): Password => Password::min(12)->letters()->numbers());

        $this->configureErrorPages();
    }

    /**
     * Páginas de erro do painel em português (F6-10), no lugar das cruas do Laravel: 403 e 404 sempre; 500 e 503 só com
     * o debug desligado (no desenvolvimento a pilha continua aparecendo). Sessão vencida (419) volta para a tela com um
     * aviso. Pedido de JSON segue recebendo JSON.
     */
    private function configureErrorPages(): void
    {
        Inertia::handleExceptionsUsing(function (ExceptionResponse $response) {
            if ($response->request->expectsJson()) {
                return null;
            }

            $status = $response->statusCode();

            if ($status === 419) {
                Inertia::flash('toast', ['type' => 'warning', 'message' => 'A página expirou. Tente de novo.']);

                // 303: depois de um PUT ou DELETE o navegador tem de voltar com GET.
                return back(303);
            }

            $mostra = in_array($status, [403, 404], true)
                || (in_array($status, [500, 503], true) && ! config('app.debug'));

            if (! $mostra) {
                return null;
            }

            // 🔒 Só o número vai para a tela, nunca a mensagem da exceção. Sem dados compartilhados de propósito: ler o
            // usuário logado quando o erro é o banco fora do ar quebraria de novo. Se nem a página der, fica a padrão.
            return rescue(fn () => $response->render('error', ['status' => $status])->toResponse($response->request));
        });
    }
}
