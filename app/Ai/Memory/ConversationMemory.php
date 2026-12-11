<?php

namespace App\Ai\Memory;

use App\Models\ConversationTurn;
use App\Models\TelegramUser;
use App\Telegram\Handlers\AgentHandler;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;

/**
 * A memória curta da conversa (PROJETO.md, 8.1 e F3-07): os últimos turnos de **cada pessoa em cada chat**, para o
 * modelo entender "é 2026", "e a da Maria?" e "muda para 12x" sem a pessoa repetir tudo.
 *
 * O que entra no histórico — e por quê:
 *  - **Só texto da conversa**: a frase que a pessoa escreveu e a resposta que ela recebeu (já sem Markdown). Não entram
 *    o bloco "CONTEXTO AUTOMÁTICO" (muda a cada mensagem: repeti-lo a cada turno gastaria token e deixaria data e
 *    pendências velhas à vista), nem os resultados das tools (são dados financeiros e podem ser grandes; o que importa
 *    das propostas abertas já vem fresco no bloco da mensagem atual).
 *  - **Janela curta**: no máximo `history_turns` turnos (10) e nada mais velho que `history_minutes` (120 min): depois
 *    de muito tempo, "hoje" e "essa" já não apontam para o que a pessoa disse. Tem `history_turns = 0` para desligar.
 *  - **Texto cortado** em {@see self::MAX_CHARS} caracteres só na cópia guardada; a mensagem atual nunca é cortada.
 *
 * A tabela se poda sozinha: cada gravação apaga, para aquela pessoa e chat, o que passou da janela. Quem chama
 * ({@see AgentHandler}) já está dentro da trava do chat, então não há duas gravações ao mesmo tempo.
 */
final class ConversationMemory
{
    /** Tamanho máximo, em caracteres, de cada texto guardado (o resto vira "…"). */
    public const MAX_CHARS = 1500;

    /** O que fica como resposta quando o modelo só criou uma proposta e não escreveu nada (o preview é que respondeu). */
    public const PROPOSAL_NOTE = 'Preparei a proposta para você conferir.';

    /** O mesmo, quando o modelo só pediu um relatório e o arquivo é que respondeu (F4-02). */
    public const REPORT_NOTE = 'Gerei o relatório e enviei o arquivo.';

    /**
     * Os turnos da janela, do mais antigo ao mais novo, como mensagens para o agente (`user`, `assistant`, `user`…).
     *
     * @return list<Message>
     */
    public function window(TelegramUser $user, int $chatId): array
    {
        $limit = $this->maxTurns();

        if ($limit === 0) {
            return [];
        }

        $turns = ConversationTurn::query()
            ->where('telegram_user_id', $user->getKey())
            ->where('chat_id', $chatId)
            ->where('created_at', '>=', $this->oldestAllowed())
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->reverse();

        $messages = [];

        foreach ($turns as $turn) {
            $messages[] = new Message('user', $turn->user_text);
            $messages[] = new AssistantMessage($turn->assistant_text);
        }

        return $messages;
    }

    /** Guarda um turno e apaga o que saiu da janela. Texto vazio de um dos lados não é guardado (a API recusa). */
    public function remember(TelegramUser $user, int $chatId, string $userText, string $assistantText): void
    {
        $userText = self::limit($userText);
        $assistantText = self::limit($assistantText);

        if ($this->maxTurns() === 0 || $userText === '' || $assistantText === '') {
            return;
        }

        DB::transaction(function () use ($user, $chatId, $userText, $assistantText): void {
            ConversationTurn::query()->create([
                'telegram_user_id' => $user->getKey(),
                'chat_id' => $chatId,
                'user_text' => $userText,
                'assistant_text' => $assistantText,
            ]);

            $this->prune($user, $chatId);
        });
    }

    /** Apaga o que passou da quantidade ou da idade da janela. */
    private function prune(TelegramUser $user, int $chatId): void
    {
        $mine = fn () => ConversationTurn::query()
            ->where('telegram_user_id', $user->getKey())
            ->where('chat_id', $chatId);

        $keep = $mine()->orderByDesc('id')->limit($this->maxTurns())->pluck('id');

        $mine()->whereNotIn('id', $keep)->delete();
        $mine()->where('created_at', '<', $this->oldestAllowed())->delete();
    }

    /** O momento mais antigo que ainda conta como "conversa recente". */
    private function oldestAllowed(): Carbon
    {
        return now()->subMinutes(max(1, (int) config('financeiro.ai.history_minutes')));
    }

    private function maxTurns(): int
    {
        return max(0, (int) config('financeiro.ai.history_turns'));
    }

    /** Uma linha de tamanho: tira espaços das pontas e corta em {@see self::MAX_CHARS} caracteres, sem partir um caractere ao meio. */
    private static function limit(string $text): string
    {
        $text = trim(mb_scrub($text));

        return mb_strlen($text) > self::MAX_CHARS ? rtrim(mb_substr($text, 0, self::MAX_CHARS - 1)).'…' : $text;
    }
}
