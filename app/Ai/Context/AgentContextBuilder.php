<?php

namespace App\Ai\Context;

use App\Domain\Enums\Role;
use App\Domain\Support\Period;
use App\Models\TelegramUser;
use Carbon\CarbonImmutable;

/**
 * Monta o {@see AgentContext} de uma mensagem: o prompt de sistema (arquivo `prompts/system.md` + catálogo
 * de cadastros ativos) e o bloco automático (data, papel, propostas pendentes e encerradas há pouco).
 * PROJETO.md, 4.1 e 8.1.
 *
 * O papel **não** vem do banco: quem chama (o `AgentHandler`, F3-06) passa o papel que o middleware já
 * resolveu pelo .env, que é a autoridade (seção 9).
 */
final class AgentContextBuilder
{
    public function __construct(
        private readonly PendingActionsContext $pendings,
    ) {}

    /**
     * @param  int  $chatId  chat da mensagem (as propostas listadas são só as deste chat)
     * @param  int|null  $replyToMessageId  `message_id` do bot a que a pessoa respondeu, se foi um *reply*
     * @param  CarbonImmutable|null  $now  só para teste; o padrão é agora. Sempre usado no fuso do app, que é o
     *                                     fuso em que o banco guarda `expires_at`
     */
    public function build(
        TelegramUser $user,
        Role $role,
        int $chatId,
        ?int $replyToMessageId = null,
        ?CarbonImmutable $now = null,
    ): AgentContext {
        $now = ($now ?? CarbonImmutable::now())->setTimezone((string) config('app.timezone'));

        return new AgentContext(
            system: $this->system(),
            volatile: $this->volatile($user, $role, $chatId, $replyToMessageId, $now),
        );
    }

    /** Regras fixas + catálogo. Nada aqui pode depender de hora, de usuário nem de pendência. */
    public function system(): string
    {
        $rules = rtrim((string) file_get_contents(app_path('Ai/prompts/system.md')));

        return $rules."\n\n".EntityCatalog::load()->render()."\n";
    }

    private function volatile(
        TelegramUser $user,
        Role $role,
        int $chatId,
        ?int $replyToMessageId,
        CarbonImmutable $now,
    ): string {
        $month = Period::fromDate($now);

        return implode("\n", [
            sprintf('[%s — escrito pelo sistema]', AgentContext::AUTOMATIC_HEADER),
            sprintf(
                'Agora: %s (%s).',
                $now->locale('pt_BR')->isoFormat('dddd, DD/MM/YYYY [às] HH:mm'),
                $now->getTimezone()->getName(),
            ),
            sprintf(
                'Hoje: %s. Mês de hoje: %s. Mês passado: %s. Próximo mês: %s.',
                $now->toDateString(),
                $month->value(),
                $month->addMonths(-1)->value(),
                $month->addMonths(1)->value(),
            ),
            $role->canWrite()
                ? 'Papel do usuário: admin (consulta e propõe alterações).'
                : 'Papel do usuário: viewer (somente consulta; você não tem ferramentas de alteração).',
            $this->pendings->render($user, $chatId, $now, $replyToMessageId),
        ]);
    }
}
