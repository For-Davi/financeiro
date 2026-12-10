<?php

namespace App\Telegram\Formatters;

/**
 * O conteúdo de um preview antes dos alertas: o que cada tipo de proposta tem a dizer. O
 * {@see PreviewFormatter} junta isto com o resultado da validação e entrega ao {@see PreviewDocument}.
 *
 * `title` e `details`/`summary` são linhas **HTML** (já escapadas); a `table` é texto puro.
 */
final readonly class PreviewBody
{
    /**
     * @param  list<string>  $details  linhas entre o título e a tabela (devedor, origem…)
     * @param  list<string>  $summary  linhas depois da tabela (total, "vai mudar")
     */
    public function __construct(
        public string $title,
        public array $details = [],
        public ?PreviewTable $table = null,
        public array $summary = [],
    ) {}
}
