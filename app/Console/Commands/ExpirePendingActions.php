<?php

namespace App\Console\Commands;

use App\Domain\Services\PendingActionService;
use Illuminate\Console\Command;

/**
 * Marca como `expired` as propostas que passaram do prazo (padrão 30 minutos) sem o clique em ✅/❌
 * (PROJETO.md, 4.2). Roda a cada minuto pelo agendador (`routes/console.php`).
 *
 * É só a arrumação: o prazo também é conferido na hora do clique, então uma proposta vencida nunca é
 * confirmada mesmo que este comando ainda não tenha passado. Toda a lógica está em
 * {@see PendingActionService::expireOverdue()}; aqui ficam a saída e o código de retorno.
 */
class ExpirePendingActions extends Command
{
    protected $signature = 'pending:expire';

    protected $description = 'Marca como expiradas as propostas que passaram do prazo sem confirmação';

    public function handle(PendingActionService $service): int
    {
        $expired = $service->expireOverdue();

        if ($expired->isEmpty()) {
            $this->components->info('Nenhuma proposta vencida.');

            return self::SUCCESS;
        }

        $this->components->info(sprintf('%d proposta(s) marcada(s) como expirada(s).', $expired->count()));

        return self::SUCCESS;
    }
}
