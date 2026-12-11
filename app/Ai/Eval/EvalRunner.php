<?php

namespace App\Ai\Eval;

use App\Ai\Context\AgentContextBuilder;
use App\Ai\FinanceAgent;
use App\Ai\ToolRegistry;
use App\Ai\Tools\Support\ProposedAction;
use App\Ai\Usage\UsageCost;
use App\Domain\Enums\PendingType;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use App\Models\PendingAction;
use App\Models\Receipt;
use App\Telegram\Formatters\AgentReply;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Throwable;

/**
 * Passa **uma frase** pelo agente de verdade e devolve o que aconteceu ({@see EvalRun}). Monta o agente exatamente como o
 * `AgentHandler` (mesmas tools do papel, mesmo prompt de sistema com o catálogo, mesmo bloco automático, histórico em
 * `messages()`), só que sem Telegram: o texto que o modelo escreve e as propostas que ele cria são o que se examina.
 *
 * **Isolamento:** tudo acontece numa transação que é **desfeita** no fim. O cenário ({@see EvalWorld}) é criado dentro dela,
 * então uma frase não vê o que a outra fez. O relógio fica parado em {@see EvalWorld::NOW} e os IDs do Telegram do cenário
 * entram nas listas de admin/viewer só durante a frase. Quem chama garante que o banco em uso é o de avaliação (o comando
 * `ai:eval` cuida disso); este executor nunca troca de banco.
 *
 * O gasto é lido do evento `StepCompleted` ({@see EvalStepRecorder}) e **não** vai para `llm_usage`: o agente do avaliador
 * não tem dono ({@see FinanceAgent::billedTo()}), e o banco de avaliação não é o do bot.
 */
final class EvalRunner
{
    public function __construct(
        private readonly ToolRegistry $registry,
        private readonly AgentContextBuilder $contexts,
        private readonly EvalStepRecorder $recorder,
    ) {}

    /** @param  string|null  $model  modelo desta rodada; `null` usa o do config (`FINANCEIRO_AI_MODEL`) */
    public function run(EvalCase $case, ?string $model = null): EvalRun
    {
        $previousNow = Carbon::getTestNow();
        $previousAdmins = config('financeiro.telegram.admin_ids');
        $previousViewers = config('financeiro.telegram.allowed_ids');

        config([
            'financeiro.telegram.admin_ids' => [EvalWorld::ADMIN_TELEGRAM_ID],
            'financeiro.telegram.allowed_ids' => [EvalWorld::VIEWER_TELEGRAM_ID],
        ]);

        $now = CarbonImmutable::parse(EvalWorld::NOW, (string) config('app.timezone'));
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);

        DB::beginTransaction();

        try {
            return $this->execute($case, $model, $now);
        } finally {
            DB::rollBack();

            config([
                'financeiro.telegram.admin_ids' => $previousAdmins,
                'financeiro.telegram.allowed_ids' => $previousViewers,
            ]);

            Carbon::setTestNow($previousNow);
            CarbonImmutable::setTestNow($previousNow);
        }
    }

    private function execute(EvalCase $case, ?string $model, CarbonImmutable $now): EvalRun
    {
        $world = EvalWorld::seed();

        if ($case->setup !== null) {
            ($case->setup)($world);
        }

        $author = $case->role->canWrite() ? $world->admin : $world->viewer;
        $chatId = (int) $author->telegram_id;

        $before = $this->domainFingerprint();

        $toolbox = $this->registry->forMessage($author, $case->role, $chatId);
        $context = $this->contexts->build($author, $case->role, $chatId, null, $now);

        $history = [];

        foreach ($case->history as [$person, $assistant]) {
            $history[] = new Message('user', $person);
            $history[] = new AssistantMessage($assistant);
        }

        // Sem `billedTo`: o gasto é do avaliador, não de uma pessoa do bot (nada vai para `llm_usage`).
        $agent = new FinanceAgent($context->system, $toolbox->tools, $history);

        $response = null;
        $error = null;
        $errorClass = null;

        $this->recorder->watch($agent);
        $started = microtime(true);

        try {
            $response = $agent->prompt($context->prompt($case->phrase), model: $model, timeout: max(1, (int) config('financeiro.ai.timeout')));
        } catch (Throwable $e) {
            $error = class_basename($e).': '.mb_substr($e->getMessage(), 0, 300);
            $errorClass = $e::class;
        } finally {
            $seconds = microtime(true) - $started;
            $steps = $this->recorder->stop();
        }

        return new EvalRun(
            world: $world,
            model: $steps !== [] ? $steps[array_key_last($steps)]->model : (string) ($model ?? config('ai.providers.anthropic.models.text.default')),
            // O que a pessoa leria: o mesmo texto limpo de Markdown que o AgentHandler envia.
            text: $response === null ? '' : AgentReply::clean($response->text),
            calls: $this->callsOf($steps, $response),
            proposals: $this->proposalsOf($toolbox->session->proposed()),
            domainChanged: $this->domainFingerprint() !== $before,
            usage: $this->usageOf($steps),
            seconds: $seconds,
            error: $error,
            errorClass: $errorClass,
        );
    }

    /**
     * @param  list<EvalStep>  $steps
     * @return list<EvalCall>
     */
    private function callsOf(array $steps, mixed $response): array
    {
        $results = [];

        if ($response !== null) {
            foreach ($response->toolResults as $result) {
                $decoded = json_decode($result->text(), true);

                $results[$result->id] = is_array($decoded) ? $decoded : null;
            }
        }

        $calls = [];

        foreach ($steps as $step) {
            foreach ($step->toolCalls as $call) {
                $calls[] = new EvalCall($call->name, $call->arguments, $results[$call->id] ?? null);
            }
        }

        return $calls;
    }

    /**
     * @param  list<ProposedAction>  $proposed
     * @return list<EvalProposal>
     */
    private function proposalsOf(array $proposed): array
    {
        $result = [];

        foreach ($proposed as $item) {
            // Lida de novo: depois de uma revisão vale o payload que ficou no banco.
            $pending = PendingAction::query()->find($item->pending->getKey()) ?? $item->pending;

            $type = $pending->type instanceof PendingType ? $pending->type : PendingType::from((string) $pending->type);

            $result[] = new EvalProposal((string) $pending->getKey(), $type, (array) $pending->payload, $item->validation);
        }

        return $result;
    }

    /** @param  list<EvalStep>  $steps */
    private function usageOf(array $steps): EvalUsage
    {
        $usage = new EvalUsage;

        foreach ($steps as $index => $step) {
            $usage = $usage->plus(new EvalUsage(
                apiCalls: 1,
                input: $step->input,
                cacheRead: $step->cacheRead,
                cacheWrite: $step->cacheWrite,
                output: $step->output,
                costUsd: UsageCost::of($step->model, $step->input, $step->cacheRead, $step->cacheWrite, $step->output),
                firstPrompt: $index === 0 ? $step->input + $step->cacheRead + $step->cacheWrite : 0,
            ));
        }

        return $usage;
    }

    /** Uma impressão digital das tabelas de domínio (inclui linhas apagadas por soft delete). */
    private function domainFingerprint(): string
    {
        $parts = [];

        foreach ([Member::class, Origin::class, Category::class, Movement::class, Receipt::class, AuditLog::class] as $model) {
            $table = (new $model)->getTable();

            $parts[] = $table.':'.md5((string) json_encode(DB::table($table)->orderBy('id')->get()));
        }

        return implode('|', $parts);
    }
}
