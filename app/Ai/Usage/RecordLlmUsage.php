<?php

namespace App\Ai\Usage;

use App\Ai\FinanceAgent;
use App\Models\LlmUsage;
use Laravel\Ai\Events\StepCompleted;
use Throwable;

/**
 * Grava em `llm_usage` **uma linha por chamada à API** do {@see FinanceAgent} (PROJETO.md, F3-08), ouvindo o
 * `StepCompleted` do `laravel/ai`. Um passo é uma chamada; uma mensagem com ferramentas faz várias.
 *
 * Por que o evento de cada passo e não o `AgentPrompted` (o da mensagem inteira): se o modelo cai no meio (sobrecarga, tempo
 * esgotado) depois de passos já pagos, o `AgentPrompted` não vem e esse gasto sumiria da conta e do teto diário.
 *
 * Só conta quem o agente diz ({@see FinanceAgent::billedTo()}); um agente sem dono (teste, uso avulso) não grava nada.
 * Este código roda **dentro** da chamada do SDK: nada daqui pode lançar, ou a resposta ao usuário morreria por causa de
 * uma linha de custo. Falha de gravação vai para o `report()` e a conversa segue.
 */
final class RecordLlmUsage
{
    public function handle(StepCompleted $event): void
    {
        $agent = $event->agent;

        if (! $agent instanceof FinanceAgent || $agent->billedTo() === null) {
            return;
        }

        try {
            $usage = $event->response->usage;

            $input = max(0, $usage->uncachedInputTokens());
            $cacheRead = max(0, (int) $usage->cacheReadInputTokens);
            $cacheWrite = max(0, (int) $usage->cacheWriteInputTokens);
            $output = max(0, $usage->outputTokens);

            if ($input + $cacheRead + $cacheWrite + $output === 0) {
                return;
            }

            // O modelo que respondeu, se o provedor o disse; senão o que foi pedido.
            $model = mb_substr((string) ($event->response->meta->model ?: $event->model), 0, 100);

            LlmUsage::query()->create([
                'telegram_user_id' => $agent->billedTo(),
                'model' => $model,
                'input_tokens' => $input,
                'output_tokens' => $output,
                'cache_read_tokens' => $cacheRead,
                'cache_write_tokens' => $cacheWrite,
                'cost_usd' => UsageCost::of($model, $input, $cacheRead, $cacheWrite, $output),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
