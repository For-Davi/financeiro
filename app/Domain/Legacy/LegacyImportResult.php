<?php

namespace App\Domain\Legacy;

final readonly class LegacyImportResult
{
    /**
     * @param  array<string, array{read: int, imported: int}>  $tables  por tabela, na ordem das FKs
     * @param  list<LegacySuspect>  $suspects
     */
    public function __construct(
        public array $tables,
        public array $suspects,
        public bool $dryRun,
    ) {}

    /** @return array<string, list<LegacySuspect>> agrupado pelo valor do tipo */
    public function suspectsByType(): array
    {
        $grouped = [];

        foreach ($this->suspects as $suspect) {
            $grouped[$suspect->type->value][] = $suspect;
        }

        return $grouped;
    }
}
