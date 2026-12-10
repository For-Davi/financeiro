<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Propostas que passaram do prazo sem clique viram `expired` (PROJETO.md, 4.2). Precisa do agendador
// rodando (`php artisan schedule:work` em desenvolvimento; um cron `schedule:run` a cada minuto em produção).
Schedule::command('pending:expire')->everyMinute()->withoutOverlapping();
