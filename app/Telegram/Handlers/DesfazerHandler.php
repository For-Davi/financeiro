<?php

namespace App\Telegram\Handlers;

use App\Domain\Actions\ActionException;
use App\Domain\Enums\Role;
use App\Domain\Proposals\UndoProposal;
use App\Domain\Services\PendingActionService;
use App\Domain\Services\UndoPlanner;
use App\Models\TelegramUser;
use App\Telegram\Formatters\DecisionText;
use App\Telegram\Formatters\PreviewFormatter;
use App\Telegram\Support\TelegramCall;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;
use Throwable;

/**
 * O comando `/desfazer` (F2-09): acha a última ação confirmada do usuário que ainda dá para desfazer e a
 * **propõe** como qualquer outra alteração: preview do que será revertido + ✅/❌. Quem reverte é o clique
 * em ✅ ({@see PendingActionHandler}), pela Action do desfazer; este handler só propõe.
 *
 * Mesmas proteções dos outros comandos: só o administrador do `.env` propõe, e falha do Telegram ou erro
 * inesperado nunca sobe (o que escapasse cairia no tratador geral, {@see ExceptionHandler}, F4-06, com uma
 * frase genérica).
 */
final class DesfazerHandler
{
    public const NOTHING = 'Não há nenhuma ação sua para desfazer.';

    public const ADMIN_ONLY = 'Só quem administra o bot pode pedir alterações.';

    public function __construct(
        private readonly UndoPlanner $planner,
        private readonly PendingActionService $service,
        private readonly PreviewSender $sender,
        private readonly PreviewFormatter $formatter,
    ) {}

    public function handle(Nutgram $bot): void
    {
        try {
            $author = TelegramUser::query()->where('telegram_id', $bot->userId())->first();

            if ($author === null) {
                $this->say($bot, DecisionText::TRY_AGAIN);

                return;
            }

            if (Role::forTelegramId($author->telegram_id)?->canWrite() !== true) {
                $this->say($bot, self::ADMIN_ONLY);

                return;
            }

            $target = $this->planner->lastUndoable((int) $author->getKey());

            if ($target === null) {
                $this->say($bot, self::NOTHING);

                return;
            }

            $result = $this->service->propose($author, (int) $bot->chatId(), new UndoProposal((string) $target->getKey(), (int) $author->getKey()));

            if (! $result->accepted()) {
                TelegramCall::attempt('sendMessage', fn () => $bot->sendMessage(
                    text: $this->formatter->errors($result->validation),
                    parse_mode: ParseMode::HTML,
                ));

                return;
            }

            $this->sender->send($bot, $result->pending, $result->validation, withEdit: false);
        } catch (ActionException $e) {
            $this->say($bot, $e->getMessage());
        } catch (Throwable $e) {
            report($e);

            $this->say($bot, DecisionText::TRY_AGAIN);
        }
    }

    private function say(Nutgram $bot, string $text): void
    {
        TelegramCall::attempt('sendMessage', fn () => $bot->sendMessage($text));
    }
}
