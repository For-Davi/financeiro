<?php

namespace App\Telegram\Formatters;

use App\Domain\Enums\EntityKind;

/**
 * Os nomes que o preview mostra no lugar dos IDs da proposta (devedor, origem, categoria). Carrega
 * tudo de uma vez, com uma consulta por tipo de entidade, e entidade arquivada continua tendo nome
 * (o histórico aponta para ela).
 *
 * ID que não existe (mais) aparece como `#12`: o preview não inventa um nome, e o validador já
 * acusa o problema nos alertas.
 */
final class PreviewNames
{
    /** @var array<string, array<int, string>> */
    private array $names = [];

    /** Busca os nomes que ainda não estão carregados; `null` na lista é ignorado. */
    public function load(EntityKind $kind, ?int ...$ids): void
    {
        $known = $this->names[$kind->value] ?? [];
        $missing = array_values(array_diff(array_unique(array_filter($ids, fn (?int $id): bool => $id !== null)), array_keys($known)));

        if ($missing === []) {
            return;
        }

        foreach ($kind->modelClass()::query()->whereKey($missing)->pluck('name', 'id') as $id => $name) {
            $this->names[$kind->value][(int) $id] = PreviewText::clean((string) $name, PreviewFormatter::VALUE_LENGTH);
        }
    }

    /** O nome (já em uma linha só); `null` se não há ID; `#id` se o ID não existe. */
    public function label(EntityKind $kind, ?int $id): ?string
    {
        if ($id === null) {
            return null;
        }

        return $this->names[$kind->value][$id] ?? "#{$id}";
    }
}
