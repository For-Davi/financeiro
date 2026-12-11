<?php

namespace App\Providers;

use App\Ai\Usage\RecordLlmUsage;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Laravel\Ai\Events\StepCompleted;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Uso da IA (F3-08): uma linha em `llm_usage` por chamada à API do agente. Registrado à mão (não fica em
        // `app/Listeners`) para não depender da descoberta automática de eventos.
        Event::listen(StepCompleted::class, RecordLlmUsage::class);
    }
}
