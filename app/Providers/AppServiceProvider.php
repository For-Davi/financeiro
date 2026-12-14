<?php

namespace App\Providers;

use App\Ai\Eval\EvalStepRecorder;
use App\Ai\Usage\RecordLlmUsage;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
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
    }
}
