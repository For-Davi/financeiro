<?php

namespace App\Console\Commands;

use App\Domain\Legacy\LegacyRegrouper;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Junta num `group_id` as parcelas que o legado deixou soltas. A regra está em
 * {@see LegacyRegrouper}; aqui só a saída (contagens e `movements#id`, nunca dado real).
 */
class LegacyRegroup extends Command
{
    protected $signature = 'legacy:regroup
        {--dry-run : Só conta o que seria reagrupado (nada é gravado)}';

    protected $description = 'Reagrupa as parcelas importadas do legado sem group_id, só nos casos sem ambiguidade';

    public function handle(): int
    {
        $result = (new LegacyRegrouper(DB::connection()))->regroup(dryRun: (bool) $this->option('dry-run'));

        $this->line('Banco: '.DB::connection()->getDatabaseName());

        if ($result->candidates() === 0) {
            $this->components->info('Nenhuma parcela sem grupo para reagrupar.');

            return self::SUCCESS;
        }

        $this->table(['Item', 'Qtd'], [
            ['Parcelas sem grupo examinadas', $result->candidates()],
            [$result->dryRun ? 'Compras a reagrupar' : 'Compras reagrupadas', $result->purchases],
            ['Parcelas nessas compras', $result->installments],
            ['Compras com alguma parcela faltando', $result->incompletePurchases],
            ['Avulsas: nenhuma outra combina', count($result->aloneIds)],
            ['Avulsas: compras idênticas', count($result->ambiguousIds)],
        ]);

        foreach (['Sem par' => $result->aloneIds, 'Idênticas' => $result->ambiguousIds] as $label => $ids) {
            if ($ids !== []) {
                $this->line("{$label} (até 10): ".$this->ids($ids));
            }
        }

        if ($result->dryRun) {
            $this->components->warn('DRY-RUN: nada foi gravado no banco.');
        }

        return self::SUCCESS;
    }

    /** @param  list<int>  $ids */
    private function ids(array $ids): string
    {
        $shown = array_map(fn (int $id): string => "movements#{$id}", array_slice($ids, 0, 10));

        return implode(', ', $shown).(count($ids) > 10 ? ', …' : '');
    }
}
