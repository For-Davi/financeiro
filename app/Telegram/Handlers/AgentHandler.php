<?php

namespace App\Telegram\Handlers;

use App\Ai\Context\AgentContextBuilder;
use App\Ai\FinanceAgent;
use App\Ai\Memory\ConversationMemory;
use App\Ai\ToolRegistry;
use App\Ai\Tools\Support\ProposalSession;
use App\Ai\Usage\DailyBudget;
use App\Ai\Usage\RecordLlmUsage;
use App\Domain\Enums\Role;
use App\Models\PendingAction;
use App\Models\TelegramUser;
use App\Telegram\Formatters\AgentReply;
use App\Telegram\Formatters\DecisionText;
use App\Telegram\Support\TelegramCall;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Laravel\Ai\Exceptions\NoSuchToolException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Messages\Message;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Properties\ChatAction;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * O texto livre de quem passou pelo porteiro vai para o agente de IA (PROJETO.md, 4.1, itens 4 a 8). Este handler
 * **orquestra**; quem pensa é o {@see FinanceAgent} e quem decide e grava é o PHP:
 *
 *  1. **Trava por chat** (`Cache::lock`): uma mensagem por vez em cada conversa, para a segunda enxergar a proposta
 *     que a primeira acabou de criar (o "é 2026" logo depois do "lance…"). Quem chega com o chat ocupado espera
 *     um pouco e, se não der, recebe um aviso; nada é perdido nem duplicado.
 *  2. **`typing`** enquanto o modelo pensa, o contexto automático (data, papel, propostas abertas, *reply*) e as
 *     tools do **papel** de quem escreveu ({@see ToolRegistry}).
 *  3. **Resposta em texto limpo** ({@see AgentReply}: sem Markdown, em mensagens que cabem no limite) e, para cada
 *     proposta que as tools criaram, o **preview gerado pelo PHP** com os botões: **enviado** se é nova, **editado
 *     na mesma mensagem** se foi uma correção ({@see PreviewSender}). Nunca vem do texto do modelo (item 7).
 *
 * Nada aqui deve escapar como exceção (o que escapasse cairia no tratador geral, {@see ExceptionHandler}, F4-06, com uma
 * frase genérica no lugar das específicas daqui):
 * toda falha vira uma frase amigável e, se não for esperada, vai para o `report()`. Se o modelo falhar **depois** de
 * criar uma proposta, ela é mostrada mesmo assim: ela existe no banco e o usuário a vê em vez de ela vencer em silêncio.
 *
 * **Memória** (F3-07): antes de chamar o modelo, os últimos turnos desta pessoa neste chat voltam como histórico; depois de
 * responder, a frase da pessoa e a resposta que ela leu são guardadas ({@see ConversationMemory}). Falha de memória nunca
 * impede a resposta.
 *
 * **Teto diário** (F3-08): antes de chamar o modelo, confere o gasto de hoje em `llm_usage` ({@see DailyBudget}); estourou,
 * responde {@see self::BUDGET_REACHED} sem gastar nada. O registro do uso é do {@see RecordLlmUsage}.
 *
 * **Relatórios** (F4-02): se o modelo chamou `generate_report`, o arquivo (PDF ou XLSX) é gerado e enviado **depois do texto
 * da resposta e antes dos previews**, pelo {@see ReportSender}, com os dados que a tool já leu. Fica fora da chamada à API
 * (o PDF leva ~2 s no teto de linhas) e, se falhar, vira uma frase em vez de derrubar o bot.
 */
final class AgentHandler
{
    public const ONLY_TEXT = 'Por enquanto só entendo mensagens de texto.';

    public const UNKNOWN_COMMAND = 'Não conheço esse comando. Use /ajuda para ver os comandos.';

    public const BUSY = 'Ainda estou respondendo à sua mensagem anterior. Tente de novo em instantes.';

    /** O modelo terminou sem dizer nada (acontece ao esgotar os passos) e nenhuma proposta nasceu. */
    public const NO_ANSWER = 'Não consegui responder a isso. Pode reformular o pedido, ou dividir em partes menores?';

    public const VIEWER_CANNOT_WRITE = 'Você tem acesso só para consultas. Lançar, editar ou apagar fica com quem administra o bot.';

    /** O modelo pediu uma tool que o agente não tem (o viewer não recebe as de escrita; ou o nome é inventado). */
    public const NO_TOOL = 'Não consegui fazer esse pedido. Pode reformulá-lo?';

    public const OVERLOADED = 'O assistente demorou demais ou está sobrecarregado. Tente de novo em instantes.';

    public const UNAVAILABLE = 'O assistente está indisponível no momento. Avise quem administra o bot.';

    /** O teto diário de gasto com IA foi atingido (F3-08): comandos e botões seguem funcionando, a conversa não. */
    public const BUDGET_REACHED = 'Atingi o limite de gasto com IA de hoje, então não consigo conversar até amanhã. Os comandos e os botões das propostas continuam funcionando.';

    /** O modelo falhou, mas uma proposta já tinha sido criada: ela vem logo em seguida. */
    public const AFTER_PARTIAL = 'Deu um problema no meio do caminho, mas a proposta abaixo já ficou pronta para conferir.';

    /** A mensagem passou do limite de caracteres (F4-06): o bot pede para dividir, sem chamar o modelo. */
    public static function tooLongText(int $length, int $limit): string
    {
        return "Sua mensagem tem {$length} caracteres e o limite é {$limit}. Divida em partes menores e mande uma de cada vez.";
    }

    public function __construct(
        private readonly AgentContextBuilder $contexts,
        private readonly ToolRegistry $registry,
        private readonly PreviewSender $sender,
        private readonly ReportSender $reportSender,
        private readonly ConversationMemory $memory,
        private readonly DailyBudget $budget,
    ) {}

    public function handle(Nutgram $bot): void
    {
        $text = $this->textOf($bot);

        if ($text === null) {
            $this->say($bot, self::ONLY_TEXT);

            return;
        }

        // Comando que nenhuma rota reconheceu: não gasta chamada à IA com ele.
        if (str_starts_with($text, '/')) {
            $this->say($bot, self::UNKNOWN_COMMAND);

            return;
        }

        // Limite de tamanho (F4-06), antes de qualquer consulta ao banco ou chamada ao modelo. Nada é guardado na memória.
        $limit = max(0, (int) config('financeiro.ai.max_input_chars'));
        $length = mb_strlen($text);

        if ($limit > 0 && $length > $limit) {
            Log::info('agente.entrada_longa', ['caracteres' => $length, 'limite' => $limit]);

            $this->say($bot, self::tooLongText($length, $limit));

            return;
        }

        $chatId = $bot->chatId();
        $telegramId = $bot->userId();

        // O papel vem do .env, a mesma autoridade do porteiro; nunca da linha de `telegram_users`.
        $role = Role::forTelegramId($telegramId);
        $author = $telegramId === null ? null : TelegramUser::query()->where('telegram_id', $telegramId)->first();

        if ($chatId === null || $role === null || $author === null) {
            $this->say($bot, DecisionText::TRY_AGAIN);

            return;
        }

        try {
            Cache::lock($this->lockKey($chatId), max(1, (int) config('financeiro.ai.lock_seconds')))
                ->block(max(0, (int) config('financeiro.ai.lock_wait_seconds')), function () use ($bot, $author, $role, $chatId, $text): void {
                    $this->converse($bot, $author, $role, $chatId, $text);
                });
        } catch (LockTimeoutException) {
            $this->say($bot, self::BUSY);
        } catch (Throwable $e) {
            report($e);

            $this->say($bot, DecisionText::TRY_AGAIN);
        }
    }

    /** Uma rodada com o agente, já dentro da trava do chat. Não lança. */
    private function converse(Nutgram $bot, TelegramUser $author, Role $role, int $chatId, string $text): void
    {
        // Teto diário (F3-08): antes de qualquer chamada ao modelo e antes do "digitando…".
        if ($this->overBudget()) {
            $this->say($bot, self::BUDGET_REACHED);

            return;
        }

        TelegramCall::attempt('sendChatAction', fn () => $bot->sendChatAction(ChatAction::TYPING));

        $reply = '';
        $failure = null;
        $session = null;
        $outbox = null;

        try {
            $toolbox = $this->registry->forMessage($author, $role, $chatId);
            $session = $toolbox->session;
            $outbox = $toolbox->outbox;

            $context = $this->contexts->build($author, $role, $chatId, $bot->message()?->reply_to_message?->message_id);

            $reply = (new FinanceAgent($context->system, $toolbox->tools, $this->recall($author, $chatId), billedTo: (int) $author->getKey()))
                ->prompt($context->prompt($text), timeout: max(1, (int) config('financeiro.ai.timeout')))
                ->text;
        } catch (Throwable $e) {
            $failure = $this->failureText($e, $role);
        }

        $hasProposals = $session !== null && $session->proposed() !== [];
        $reports = $outbox === null ? [] : $outbox->requested();

        // O que a pessoa leu como resposta do bot nesta rodada; é isso (e não o que o modelo pensou) que vai para o histórico.
        $answer = '';

        if ($failure !== null) {
            $this->say($bot, $hasProposals ? self::AFTER_PARTIAL : $failure);

            $answer = $hasProposals ? self::AFTER_PARTIAL : '';
        } else {
            $cleaned = AgentReply::clean($reply);
            $pages = AgentReply::pages($cleaned);

            foreach ($pages as $page) {
                $this->say($bot, $page);
            }

            if ($pages === [] && ! $hasProposals && $reports === []) {
                $this->say($bot, self::NO_ANSWER);
            }

            // Só a tabela (ou o arquivo) do PHP respondeu, o modelo não escreveu nada: fica a nota, para o turno não sumir do histórico.
            $answer = $pages !== [] ? $cleaned : match (true) {
                $hasProposals => ConversationMemory::PROPOSAL_NOTE,
                $reports !== [] => ConversationMemory::REPORT_NOTE,
                default => '',
            };
        }

        // Os relatórios que o modelo pediu (F4-02): o arquivo sai do PHP, a partir dos dados que a tool leu. Falha vira frase.
        foreach ($reports as $request) {
            $problem = $this->reportSender->send($bot, $chatId, $request);

            if ($problem !== null) {
                $this->say($bot, $problem);
            }
        }

        if ($session !== null) {
            $unshown = $this->showProposals($bot, $session);

            if ($unshown > 0) {
                $this->say($bot, $this->unshownText($unshown));
            }
        }

        // Erro sem proposta não vira memória: a pessoa vai repetir o pedido, e uma frase de erro não ajuda o modelo.
        $this->remember($author, $chatId, $text, $answer);
    }

    /**
     * Já estourou o teto de hoje? Se não der para saber (erro no banco), **libera**: o teto é uma proteção de custo e não
     * pode derrubar o bot por causa de uma consulta que falhou. O erro vai para o `report()`.
     */
    private function overBudget(): bool
    {
        try {
            if (! $this->budget->exceeded()) {
                return false;
            }
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        Log::warning('agente.teto_diario', ['teto_usd' => $this->budget->limit(), 'gasto_usd' => $this->budget->spent()]);

        return true;
    }

    /**
     * O histórico recente desta pessoa neste chat. Uma falha na memória não pode impedir a resposta: sem histórico a
     * conversa segue, só sem lembrar.
     *
     * @return list<Message>
     */
    private function recall(TelegramUser $author, int $chatId): array
    {
        try {
            return $this->memory->window($author, $chatId);
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }

    private function remember(TelegramUser $author, int $chatId, string $text, string $answer): void
    {
        try {
            $this->memory->remember($author, $chatId, $text, $answer);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Mostra o preview de cada proposta criada ou revisada: **envia** a nova, **edita** a que já tinha mensagem.
     *
     * @return int quantas propostas o Telegram não deixou mostrar
     */
    private function showProposals(Nutgram $bot, ProposalSession $session): int
    {
        $unshown = 0;

        foreach ($session->proposed() as $proposed) {
            // Lida de novo: o `message_id` que vale é o do banco, não o que a tool viu ao criar.
            $pending = PendingAction::query()->find($proposed->pending->getKey()) ?? $proposed->pending;

            try {
                if ($pending->message_id === null) {
                    $this->sender->send($bot, $pending, $proposed->validation, withEdit: true);

                    continue;
                }

                try {
                    $this->sender->edit($bot, $pending, $proposed->validation, withEdit: true);
                } catch (TelegramException $e) {
                    // Não deu para editar (mensagem apagada, rede): manda uma nova e tira os botões da velha, para o
                    // ✅ antigo não ficar valendo sobre uma tabela que já não é a da proposta.
                    Log::warning('telegram.chamada_falhou', ['metodo' => 'editMessageText', 'erro' => $e->getMessage()]);

                    $this->closeButtons($bot, $pending);
                    $this->sender->send($bot, $pending, $proposed->validation, withEdit: true);
                }
            } catch (TelegramException $e) {
                Log::warning('telegram.chamada_falhou', ['metodo' => 'sendMessage', 'erro' => $e->getMessage()]);

                $unshown++;
            } catch (Throwable $e) {
                report($e);

                $unshown++;
            }
        }

        return $unshown;
    }

    private function closeButtons(Nutgram $bot, PendingAction $pending): void
    {
        TelegramCall::attempt('editMessageReplyMarkup', fn () => $bot->editMessageReplyMarkup(
            chat_id: $pending->chat_id,
            message_id: $pending->message_id,
            reply_markup: InlineKeyboardMarkup::make(),
        ));
    }

    /** A frase para o usuário quando o agente falhou; o que não é esperado também vai para o `report()`. */
    private function failureText(Throwable $e, Role $role): string
    {
        if ($e instanceof NoSuchToolException) {
            // O viewer não recebe as tools de escrita (F3-05); se o modelo tenta mesmo assim, o SDK lança isto.
            Log::info('agente.tool_inexistente', ['papel' => $role->value]);

            return $role->canWrite() ? self::NO_TOOL : self::VIEWER_CANNOT_WRITE;
        }

        if ($e instanceof RateLimitedException || $e instanceof ProviderOverloadedException
            || $e instanceof ProviderConnectionException || $e instanceof ConnectionException) {
            Log::warning('agente.indisponivel', ['erro' => $e::class]);

            return self::OVERLOADED;
        }

        report($e);

        if ($e instanceof InsufficientCreditsException || $e instanceof InvalidApiKeyException) {
            return self::UNAVAILABLE;
        }

        return DecisionText::TRY_AGAIN;
    }

    private function unshownText(int $count): string
    {
        $minutes = (int) config('financeiro.rules.pending_ttl_minutes');

        return ($count === 1 ? 'Não consegui mostrar a proposta.' : "Não consegui mostrar {$count} propostas.")
            ." Elas vencem sozinhas em {$minutes} minutos; se ainda precisar, peça de novo.";
    }

    /** O texto da mensagem, ou `null` quando não é texto (foto, voz, figurinha…) ou vem vazio. */
    private function textOf(Nutgram $bot): ?string
    {
        $text = $bot->message()?->text;

        if (! is_string($text) || trim($text) === '') {
            return null;
        }

        return trim($text);
    }

    private function lockKey(int $chatId): string
    {
        return 'agente:chat:'.$chatId;
    }

    private function say(Nutgram $bot, string $text): void
    {
        TelegramCall::attempt('sendMessage', fn () => $bot->sendMessage($text));
    }
}
