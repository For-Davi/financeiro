<?php

namespace App\Domain\Legacy;

/**
 * Uma linha suspeita do legado. `detail` descreve o problema só com formatos e IDs:
 * nunca com nome de devedor nem descrição (o relatório pode ser compartilhado).
 */
final readonly class LegacySuspect
{
    public function __construct(
        public string $table,
        public int $id,
        public SuspectType $type,
        public string $detail,
    ) {}
}
