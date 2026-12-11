<?php

namespace App\Telegram\Formatters;

use App\Ai\Usage\UsageGroup;
use App\Ai\Usage\UsageSummary;
use App\Ai\Usage\UsageTotals;

/**
 * O texto do `/custo` (PROJETO.md, F4-03): transforma o {@see UsageSummary} numa mensagem de texto puro (sem HTML, então
 * nada do que vem do banco precisa de escape). Só formata: as contas ficam no `UsageSummary`.
 *
 * Dinheiro é sempre texto e nunca passa por `float`; só a contagem de tokens, que é inteira, vira "mi" (milhões) para ficar
 * legível. Valores abaixo de US$ 1 mostram 4 casas (uma chamada custa frações de centavo).
 */
final class CostText
{
    private const MONTHS = [1 => 'janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];

    public function render(UsageSummary $s): string
    {
        $lines = [
            '💰 Custo da IA · '.$s->now->format('d/m/Y H:i'),
            '',
            ...$this->today($s),
            '',
        ];

        $room = $this->room($s);

        if ($room !== []) {
            array_push($lines, ...$room);
            $lines[] = '';
        }

        array_push($lines, ...$this->month($s));
        $lines[] = '';
        array_push($lines, ...$this->week($s));
        $lines[] = '';
        array_push($lines, ...$this->groups('POR MODELO (no mês)', $s->byModel, withWarning: true));
        array_push($lines, ...$this->groups('POR PESSOA (no mês)', count($s->byUser) > 1 ? $s->byUser : [], withWarning: false));
        array_push($lines, ...$this->notes($s));

        return rtrim(implode("\n", $lines));
    }

    /** @return list<string> */
    private function today(UsageSummary $s): array
    {
        $t = $s->today;
        $lines = ['HOJE (desde 00:00)'];

        $percent = $s->percentUsed();
        $lines[] = $s->isOff()
            ? 'Gasto: '.$this->usd($s->spentTodayUsd).' (o teto de hoje é zero)'
            : 'Gasto: '.$this->usd($s->spentTodayUsd).' de '.$this->usd($s->limitUsd).' ('.$this->percent((string) $percent).')';

        $until = $this->duration($s->secondsToMidnight());

        if ($s->isOff()) {
            $lines[] = '⚠️ A IA está desligada de propósito: o teto de hoje é zero.';
        } elseif ($s->exceeded()) {
            $lines[] = "⛔ Teto atingido: a IA só volta à meia-noite (em {$until}). Comandos e botões continuam funcionando.";
        } else {
            $lines[] = 'Falta: '.$this->usd($s->remainingUsd())." · o dia vira em {$until}";
        }

        if ($t->isEmpty()) {
            $lines[] = 'Nenhuma chamada à API hoje.';

            return $lines;
        }

        $last = $t->lastAt?->format('H:i');
        $lines[] = 'Chamadas à API: '.$t->calls.($last !== null ? " (a última às {$last})" : '');
        array_push($lines, ...$this->tokenLines($t));

        $average = $t->averageCostPerCall();
        $lines[] = 'Média: '.$this->usd((string) $average).' por chamada';

        return $lines;
    }

    /** O que ainda cabe no teto de hoje. Vazio quando não há o que mostrar (teto zero ou já estourado). @return list<string> */
    private function room(UsageSummary $s): array
    {
        if ($s->isOff() || $s->exceeded()) {
            return [];
        }

        $left = $s->headroomTokens();
        $lines = [
            'AINDA CABE HOJE',
            'Só pelo teto, cada faixa valendo sozinha (não se somam):',
        ];

        foreach ([['input', 'de entrada sem cache'], ['cache_read', 'lidos do cache'], ['output', 'de saída']] as [$band, $label]) {
            if ($left[$band] !== null) {
                $lines[] = '• ≈ '.$this->tokens($left[$band])." tokens {$label}";
            }
        }

        $calls = $s->callsLeftAtRecentPace();
        $tokens = $s->tokensLeftAtRecentPace();

        if ($calls === null || $tokens === null) {
            $lines[] = 'Sem chamadas nos últimos 7 dias para estimar o seu ritmo.';

            return $lines;
        }

        $lines[] = 'No ritmo dos últimos 7 dias ('.$this->usd((string) $s->last7Days->averageCostPerCall()).' e '
            .$this->tokens((int) $s->last7Days->averageTokensPerCall()).' tokens por chamada): ≈ '
            .$this->calls($calls).', ≈ '.$this->tokens($tokens).' tokens.';

        return $lines;
    }

    /** @return list<string> */
    private function month(UsageSummary $s): array
    {
        $m = $s->month;
        $lines = ['MÊS · '.self::MONTHS[$s->now->month].' de '.$s->now->year];

        if ($m->isEmpty()) {
            $lines[] = 'Nenhuma chamada à API neste mês.';

            return $lines;
        }

        $lines[] = 'Gasto: '.$this->usd($m->costUsd).' em '.$this->calls($m->calls);
        array_push($lines, ...$this->tokenLines($m));
        $lines[] = 'Média por dia: '.$this->usd($s->averagePerDay()).' · projeção até o fim do mês: '.$this->usd($s->projectedMonth());

        if ($s->priciestDay !== null) {
            $lines[] = 'Dia mais caro: '.$s->priciestDay->date->format('d/m').' ('.$this->usd($s->priciestDay->totals->costUsd).')';
        }

        return $lines;
    }

    /** @return list<string> */
    private function week(UsageSummary $s): array
    {
        $lines = ['ÚLTIMOS 7 DIAS'];

        foreach ($s->days as $i => $day) {
            $label = $day->date->format('d/m').($i === 0 ? ' (hoje)' : '');
            $lines[] = $day->totals->isEmpty()
                ? "{$label} · sem uso"
                : "{$label} · ".$this->usd($day->totals->costUsd).' · '.$this->calls($day->totals->calls);
        }

        return $lines;
    }

    /**
     * @param  list<UsageGroup>  $groups
     * @return list<string>
     */
    private function groups(string $title, array $groups, bool $withWarning): array
    {
        if ($groups === []) {
            return [];
        }

        $lines = [$title];

        foreach ($groups as $group) {
            $line = '• '.$group->label.': '.$this->usd($group->totals->costUsd).' · '.$this->calls($group->totals->calls).' · '.$this->tokens($group->totals->totalTokens()).' tokens';

            if ($withWarning && ! $group->hasRates) {
                $line .= ' ⚠️ sem tarifa cadastrada: custo estimado pela tarifa mais alta';
            }

            $lines[] = $line;
        }

        $lines[] = '';

        return $lines;
    }

    /** @return list<string> */
    private function notes(UsageSummary $s): array
    {
        $lines = [
            'ℹ️ Os valores são uma estimativa, feita com a tabela de preços configurada no bot (financeiro.ai.pricing); confira no Console da Anthropic (platform.claude.com).',
            'O saldo de créditos e a fatura da conta o bot não consegue ver: a API só os mostra para uma chave de administrador, que o bot não tem.',
            'Entram só as chamadas do bot; a avaliação (ai:eval) e testes não são gravadas.',
        ];

        if (! $s->modelHasRates) {
            array_unshift($lines, "⚠️ O modelo configurado ({$s->model}) não tem tarifa na tabela: o custo dele é estimado pela tarifa mais alta.");
        }

        return $lines;
    }

    /** @return list<string> */
    private function tokenLines(UsageTotals $t): array
    {
        $lines = ['Tokens: '.$this->tokens($t->totalTokens()).' no total'];
        $lines[] = '   entrada sem cache '.$this->tokens($t->inputTokens).' · lidos do cache '.$this->tokens($t->cacheReadTokens);
        $lines[] = '   gravados no cache '.$this->tokens($t->cacheWriteTokens).' · saída '.$this->tokens($t->outputTokens);

        $share = $t->cacheShare();

        if ($share !== null) {
            $lines[] = 'Cache: '.(int) round($share * 100).'% da entrada veio do cache';
        }

        return $lines;
    }

    private function calls(int $n): string
    {
        return $n === 1 ? '1 chamada' : $this->number($n).' chamadas';
    }

    private function number(int $n): string
    {
        return number_format($n, 0, ',', '.');
    }

    /** Tokens: o número inteiro até 999.999 e, acima disso, em milhões ("1,25 mi"). */
    private function tokens(int $n): string
    {
        return $n < 1_000_000 ? $this->number($n) : number_format($n / 1_000_000, 2, ',', '.').' mi';
    }

    /** Percentual vindo do bcmath com 1 casa ("0.6" → "0,6%"). */
    private function percent(string $value): string
    {
        return str_replace('.', ',', $value).'%';
    }

    /** "8h 12min", "2h" ou "45min" (arredonda os segundos para cima). */
    private function duration(int $seconds): string
    {
        $minutes = intdiv(max(0, $seconds) + 59, 60);
        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;

        if ($hours === 0) {
            return "{$minutes}min";
        }

        return $rest === 0 ? "{$hours}h" : "{$hours}h {$rest}min";
    }

    /**
     * US$ em texto, sem float: 4 casas abaixo de US$ 1 e 2 a partir daí, arredondando meio para cima. O que é maior que
     * zero mas some no arredondamento aparece como "menos de US$ 0,0001".
     */
    private function usd(string $value): string
    {
        $decimals = bccomp($value, '1', 6) >= 0 ? 2 : 4;
        $rounded = $this->round($value, $decimals);

        // 0,99996 arredonda para 1,0000: de US$ 1 em diante o padrão é 2 casas.
        if ($decimals === 4 && bccomp($rounded, '1', 4) >= 0) {
            $decimals = 2;
            $rounded = $this->round($value, $decimals);
        }

        if (bccomp($rounded, '0', $decimals) === 0 && bccomp($value, '0', 6) > 0) {
            return 'menos de US$ 0,0001';
        }

        [$whole, $fraction] = explode('.', $rounded);
        $whole = (string) preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $whole);

        return "US$ {$whole},{$fraction}";
    }

    /** Arredonda meio para cima na casa pedida (o `bcadd` corta, então soma-se meia unidade da última casa antes). */
    private function round(string $value, int $decimals): string
    {
        return bcadd(bcadd($value, '0.'.str_repeat('0', $decimals).'5', $decimals + 1), '0', $decimals);
    }
}
