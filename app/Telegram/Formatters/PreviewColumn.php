<?php

namespace App\Telegram\Formatters;

/**
 * Uma coluna da tabela do preview. `hoist` marca a coluna que, quando todas as linhas têm o mesmo
 * valor nela, sobe para o cabeçalho da mensagem em vez de se repetir em cada linha (veja
 * {@see PreviewTable::layout()}). `max` é a largura máxima da célula; o que passar é cortado com "…".
 */
final readonly class PreviewColumn
{
    public function __construct(
        public string $key,
        public string $label,
        public bool $right = false,
        public bool $hoist = false,
        public int $max = 18,
    ) {}
}
