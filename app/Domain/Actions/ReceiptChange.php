<?php

namespace App\Domain\Actions;

use App\Models\Receipt;

/**
 * O que uma Action fez numa linha de `receipts`: o estado antes e depois. Mesmo papel da
 * {@see MovementChange} (matéria-prima do `audit_logs`, F2-05, e do `/desfazer`, F2-09):
 *
 *  - criar: `before` é `null`;
 *  - alterar: os dois estados;
 *  - apagar: `after` tem `deleted_at` preenchido (soft delete).
 *
 * Os estados são só os campos de domínio ({@see self::snapshot()}), em tipos simples e prontos para
 * JSON; `value` é a string decimal (`"300.00"`), nunca float.
 */
final readonly class ReceiptChange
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

    public static function created(Receipt $receipt): self
    {
        return new self((int) $receipt->id, null, self::snapshot($receipt));
    }

    /** @param  array<string, mixed>  $before  {@see self::snapshot()} tirado antes da mudança */
    public static function between(array $before, Receipt $after): self
    {
        return new self((int) $after->id, $before, self::snapshot($after));
    }

    /**
     * Os campos de domínio da linha, em tipos simples. Não inclui `id`, `created_at` nem
     * `updated_at`: o que importa para reverter é o que o usuário enxerga.
     *
     * @return array<string, mixed>
     */
    public static function snapshot(Receipt $receipt): array
    {
        return [
            'value' => (string) $receipt->value,
            'period' => $receipt->period,
            'date_receipt' => $receipt->date_receipt?->toDateString(),
            'member_id' => $receipt->member_id === null ? null : (int) $receipt->member_id,
            'description' => $receipt->description,
            'deleted_at' => $receipt->deleted_at?->format('Y-m-d H:i:s'),
        ];
    }
}
