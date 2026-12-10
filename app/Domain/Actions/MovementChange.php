<?php

namespace App\Domain\Actions;

use App\Models\Movement;

/**
 * O que uma Action fez numa linha de `movements`: o estado antes e depois. É a matéria-prima do
 * `audit_logs` (F2-05) e do `/desfazer` (F2-09): só a Action sabe o "antes", porque é ela que
 * seleciona as linhas.
 *
 *  - criar: `before` é `null`;
 *  - alterar: os dois estados;
 *  - apagar: `after` tem `deleted_at` preenchido (soft delete).
 *
 * Os estados são só os campos de domínio ({@see self::snapshot()}), com tipos simples (texto,
 * inteiro, `null`), prontos para virar JSON. `value` é a string decimal (`"33.34"`), nunca float.
 */
final readonly class MovementChange
{
    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function __construct(
        public int $id,
        public ?array $before,
        public ?array $after,
    ) {}

    public static function created(Movement $movement): self
    {
        return new self((int) $movement->id, null, self::snapshot($movement));
    }

    /** @param  array<string, mixed>  $before  {@see self::snapshot()} tirado antes da mudança */
    public static function between(array $before, Movement $after): self
    {
        return new self((int) $after->id, $before, self::snapshot($after));
    }

    /** O grupo da parcela, se tem (lançamentos antigos do legado não têm). */
    public function groupId(): ?string
    {
        return ($this->after ?? $this->before)['group_id'] ?? null;
    }

    /**
     * Os campos de domínio da linha, em tipos simples. Não inclui `id`, `created_at` nem
     * `updated_at`: o que importa para reverter é o que o usuário enxerga.
     *
     * @return array<string, mixed>
     */
    public static function snapshot(Movement $movement): array
    {
        return [
            'group_id' => $movement->group_id,
            'value' => (string) $movement->value,
            'date_buy' => $movement->date_buy?->toDateString(),
            'period' => $movement->period,
            'member_id' => self::intOrNull($movement->member_id),
            'origin_id' => self::intOrNull($movement->origin_id),
            'category_id' => self::intOrNull($movement->category_id),
            'description' => $movement->description,
            'installment' => $movement->installment,
            'deleted_at' => $movement->deleted_at?->format('Y-m-d H:i:s'),
        ];
    }

    private static function intOrNull(mixed $id): ?int
    {
        return $id === null ? null : (int) $id;
    }
}
