<?php

namespace App\Telegram\Middleware;

use App\Domain\Enums\Role;
use App\Models\TelegramUser;
use App\Telegram\Commands\MeuIdCommand;
use Illuminate\Support\Facades\Log;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use Throwable;

/**
 * Porteiro do bot (PROJETO.md, seções 4.1 e 9). É middleware global: roda antes
 * de qualquer handler, então o padrão é NEGAR.
 *
 *  1. Só chat privado (grupos, canais etc. são ignorados).
 *  2. Só quem está na allowlist, comparando from.id (nunca o username).
 *  3. Quem não está: silêncio total (não revela que o bot existe) + log,
 *     sem gravar o texto da mensagem.
 *  4. Quem está: o perfil é registrado/atualizado em telegram_users (só autorizados).
 *
 * Única exceção: o texto exato "/meuid", com TELEGRAM_ENABLE_MEUID=true. Quem
 * não está autorizado recebe só o próprio ID e a cadeia de handlers termina
 * aqui, sem chegar a nenhum outro.
 */
class AllowedUsers
{
    public function __invoke(Nutgram $bot, callable $next): void
    {
        if ($bot->chat()?->type !== ChatType::PRIVATE) {
            $this->deny($bot, 'chat_nao_privado');

            return;
        }

        $id = $bot->userId();
        $role = Role::forTelegramId($id);

        if ($id !== null && $role !== null) {
            $this->registerProfile($bot, $id, $role);
            $next($bot);

            return;
        }

        if ($this->isMeuIdRequest($bot)) {
            $bot->sendMessage(MeuIdCommand::mensagem($bot->userId()));

            return;
        }

        $this->deny($bot, 'fora_da_allowlist');
    }

    /**
     * Mantém o espelho em telegram_users (perfil, papel, last_seen_at) só de quem já foi
     * autorizado pelo .env: estranhos nunca viram registro. É só anotação, então uma falha
     * aqui (ex.: banco fora do ar) é reportada, mas não impede a resposta: a exceção
     * interromperia a cadeia, e a pessoa receberia só a frase genérica do tratador geral.
     */
    private function registerProfile(Nutgram $bot, int $id, Role $role): void
    {
        try {
            // `??` em vez de acesso direto: propriedade tipada não inicializada lança Error.
            $user = $bot->user();
            $nome = trim(($user?->first_name ?? '').' '.($user?->last_name ?? ''));

            TelegramUser::registerSeen(
                $id,
                $role,
                $nome !== '' ? mb_substr($nome, 0, 255) : null,
                $user?->username ?? null,
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function isMeuIdRequest(Nutgram $bot): bool
    {
        if (! config('financeiro.telegram.enable_meuid')) {
            return false;
        }

        // update->message só existe em updates de mensagem (não em cliques de botão).
        $texto = $bot->update()?->message?->text;

        return is_string($texto)
            && preg_match('/^\/meuid(@\w+)?$/i', trim($texto)) === 1;
    }

    private function deny(Nutgram $bot, string $motivo): void
    {
        // Chat::$type é ChatType|string: um tipo que o enum não conhece vem como string.
        // Negar não pode lançar exceção (cada mensagem de estranho viraria um erro no log), então não assumimos enum.
        $tipo = $bot->chat()?->type;

        Log::warning('telegram.acesso_negado', [
            'motivo' => $motivo,
            'from_id' => $bot->userId(),
            'chat_type' => $tipo instanceof ChatType ? $tipo->value : $tipo,
            // `??` em vez de updateId(): em propriedade tipada não inicializada (como nos
            // updates do bot falso) o acesso direto lança Error; aqui devolve null.
            'update_id' => $bot->update()?->update_id ?? null,
        ]);
    }
}
