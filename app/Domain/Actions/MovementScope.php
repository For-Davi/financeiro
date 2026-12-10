<?php

namespace App\Domain\Actions;

use Illuminate\Support\Str;

/**
 * Quais lançamentos uma alteração ou exclusão atinge (PROJETO.md, 7, regra 6): **só esta**,
 * **todas do grupo**, **a partir da parcela N** (ou de N a M) ou **IDs específicos**.
 *
 * É só a descrição do escopo; quem a transforma em linhas é o {@see MovementSelector}. Na hora de
 * propor, o escopo é resolvido em IDs para o preview mostrar exatamente o que será atingido, e o
 * payload da pendência guarda `ids(...)`; os escopos de grupo servem a quem consulta e propõe.
 *
 * Lançamento antigo do legado sem `group_id` não tem grupo: só dá para atingi-lo por ID.
 */
final readonly class MovementScope
{
    /**
     * @param  list<int>  $ids  preenchido só no escopo por IDs
     * @param  int|null  $from  primeira parcela do intervalo; `null` = o grupo inteiro
     */
    private function __construct(
        public array $ids = [],
        public ?string $groupId = null,
        public ?int $from = null,
        public ?int $to = null,
    ) {}

    /**
     * IDs específicos (repetidos são ignorados).
     *
     * @param  array<int>  $ids
     *
     * @throws ActionException
     */
    public static function ids(array $ids): self
    {
        $ids = array_values(array_unique($ids));

        if ($ids === []) {
            throw new ActionException('Informe pelo menos um lançamento.');
        }

        foreach ($ids as $id) {
            if (! is_int($id) || $id < 1) {
                throw new ActionException('Identificador de lançamento inválido.');
            }
        }

        return new self(ids: $ids);
    }

    /** Só este lançamento. */
    public static function only(int $id): self
    {
        return self::ids([$id]);
    }

    /**
     * Todas as parcelas do grupo.
     *
     * @throws ActionException
     */
    public static function group(string $groupId): self
    {
        return new self(groupId: self::checkedGroupId($groupId));
    }

    /**
     * As parcelas de `$from` a `$to` do grupo; sem `$to`, de `$from` em diante.
     * "Apaga as parcelas 4 a 6" é `installments($grupo, 4, 6)`.
     *
     * @throws ActionException
     */
    public static function installments(string $groupId, int $from, ?int $to = null): self
    {
        if ($from < 1 || ($to !== null && $to < $from)) {
            throw new ActionException('Intervalo de parcelas inválido: use números a partir de 1 e o fim não pode vir antes do começo.');
        }

        return new self(groupId: self::checkedGroupId($groupId), from: $from, to: $to);
    }

    /** `true` quando o escopo é por IDs específicos (e não por grupo). */
    public function isByIds(): bool
    {
        return $this->groupId === null;
    }

    private static function checkedGroupId(string $groupId): string
    {
        if (! Str::isUuid($groupId)) {
            throw new ActionException('Identificador de grupo inválido.');
        }

        return $groupId;
    }
}
