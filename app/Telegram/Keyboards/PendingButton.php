<?php

namespace App\Telegram\Keyboards;

/**
 * Os botões de uma proposta (PROJETO.md, 4.2) e o `callback_data` de cada um: `a:{uuid}:{ação}`,
 * 41 bytes (o Telegram aceita até 64). O `{uuid}` é o `id` da `pending_actions`.
 */
enum PendingButton: string
{
    /** ✅ grava a proposta. */
    case Confirm = 'ok';

    /** ❌ descarta a proposta. */
    case Cancel = 'no';

    /** ✏️ pede para o usuário responder com a correção (quem entende a resposta é o agente, Fase 3). */
    case Edit = 'ed';

    /** 🔎 manda o preview inteiro, quando a mensagem teve que cortar a tabela. */
    case ViewAll = 'all';

    /** Começo de todo `callback_data` de proposta (o resto do bot pode ter outros prefixos). */
    public const PREFIX = 'a';

    /** O padrão da rota do Nutgram para estes botões (os parâmetros são restritos em `routes/telegram.php`). */
    public const ROUTE = self::PREFIX.':{id}:{action}';

    /** Como um UUID aparece no `callback_data` (maiúsculas ou minúsculas). */
    public const UUID_PATTERN = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    public function callbackData(string $pendingId): string
    {
        return self::PREFIX.':'.$pendingId.':'.$this->value;
    }

    /** @return list<string> `ok`, `no`, `ed`, `all` */
    public static function actions(): array
    {
        return array_map(fn (self $button): string => $button->value, self::cases());
    }
}
