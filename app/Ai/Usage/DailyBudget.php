<?php

namespace App\Ai\Usage;

use App\Models\LlmUsage;
use Illuminate\Support\Facades\Log;

/**
 * O teto diário de gasto com IA (PROJETO.md, 8.1 e F3-08): `FINANCEIRO_LLM_DAILY_BUDGET_USD`, em US$, **somando todos os
 * usuários** (quem paga a conta é uma pessoa só). Estourou, o `AgentHandler` não chama mais o modelo até a virada do dia
 * (meia-noite no fuso do app) e só os comandos fixos e os botões das propostas respondem.
 *
 * O teto é conferido **antes** de cada mensagem, com o que `llm_usage` já tem: a mensagem que cruza o teto termina
 * normalmente (não dá para saber o custo de antemão), então o gasto passa do teto por, no máximo, uma mensagem. Duas
 * mensagens de chats diferentes ao mesmo tempo podem passar juntas pela conferência, pelo mesmo motivo.
 *
 * Valor inválido (texto, negativo, vazio) conta como **zero** e a IA fica desligada, com um aviso no log: errar para o
 * lado de não gastar. A vírgula é aceita ("1,50").
 */
final class DailyBudget
{
    /** O teto, em US$ com 6 casas. */
    public function limit(): string
    {
        $raw = trim((string) config('financeiro.ai.daily_budget_usd'));
        $normalized = str_replace(',', '.', $raw);

        if (preg_match('/^\d+(\.\d+)?$/', $normalized) !== 1) {
            Log::warning('agente.teto_invalido', ['valor' => $raw]);

            return '0.000000';
        }

        return bcadd($normalized, '0', 6);
    }

    /** O gasto de hoje (desde a meia-noite no fuso do app), de todos os usuários, em US$ com 6 casas. */
    public function spent(): string
    {
        $total = LlmUsage::query()
            ->where('created_at', '>=', now()->startOfDay())
            ->selectRaw('COALESCE(SUM(cost_usd), 0) as total')
            ->value('total');

        return bcadd((string) $total, '0', 6);
    }

    /** Já gastou o teto de hoje? Chegar exatamente nele conta como estourar. */
    public function exceeded(): bool
    {
        return bccomp($this->spent(), $this->limit(), 6) >= 0;
    }
}
