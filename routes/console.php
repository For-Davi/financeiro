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

// Backup diário do MySQL (F4-04): `mysqldump` comprimido em storage/backups/mysql, e só depois de um backup novo dar certo
// os antigos são apagados pela regra de retenção. O horário e a retenção vêm de `config/financeiro.php` (seção `backup`).
// A trava expira em 2 h para um processo morto não bloquear os próximos dias (o padrão do Laravel seriam 24 h).
Schedule::command('db:backup')->dailyAt((string) config('financeiro.backup.time'))->withoutOverlapping(120);
