<?php

namespace App\Telegram\Formatters;

/**
 * O preview de uma proposta, pronto para o Telegram (`parse_mode` HTML).
 *
 * `text` cabe em {@see PreviewDocument::LIMIT} caracteres e é o que vai na mensagem com os botões.
 * Quando `truncated` é `true`, ele mostra só as primeiras e as últimas linhas (e/ou parte dos alertas)
 * e `pages` traz tudo, em mensagens que também cabem no limite: é o que o botão 🔎 "ver todas" envia.
 * Sem truncar, `pages` é só `[text]`.
 *
 * `canConfirm` é `false` quando a proposta tem **erro** (por exemplo, uma entidade foi arquivada
 * depois do pedido): o botão ✅ não deve aparecer.
 */
final readonly class Preview
{
    /** @param  list<string>  $pages */
    public function __construct(
        public string $text,
        public array $pages,
        public bool $truncated,
        public bool $canConfirm,
    ) {}
}
