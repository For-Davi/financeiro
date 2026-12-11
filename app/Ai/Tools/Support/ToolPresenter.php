<?php

namespace App\Ai\Tools\Support;

use App\Domain\Support\Money;
use App\Domain\Support\Period;
use App\Models\Movement;
use App\Models\Receipt;
use Carbon\CarbonInterface;

/**
 * Como os dados saem para o modelo: dinheiro `R$ 1.250,50`, data `10/12/2026`, competência `01/2027` (o
 * formato em que o prompt manda responder), e todo texto do banco em **uma linha e com tamanho limitado**.
 *
 * O limite não é só economia de tokens: nome e descrição são texto digitado pelo usuário (ou vindo do
 * legado) e podem parecer instrução; uma linha curta, dentro de um campo JSON, dá pouco espaço para isso.
 */
final class ToolPresenter
{
    /** Uma linha só, sem caracteres de controle, cortada em `$max` caracteres; vazio vira `null`. */
    public static function text(?string $text, int $max = 120): ?string
    {
        if ($text === null) {
            return null;
        }

        $oneLine = trim((string) preg_replace('/[\s\p{Cc}]+/u', ' ', $text));

        if ($oneLine === '') {
            return null;
        }

        return mb_strlen($oneLine) > $max ? mb_substr($oneLine, 0, $max - 1).'…' : $oneLine;
    }

    public static function date(?CarbonInterface $date): ?string
    {
        return $date?->format('d/m/Y');
    }

    /** `2027-01` → `01/2027`; o que não é uma competência segue como está (o legado tem períodos estranhos). */
    public static function period(?string $period): ?string
    {
        return Period::tryParse($period)?->label() ?? self::text($period, 20);
    }

    /** @return array<string, mixed> uma linha de `query_movements` / `list_installments`, sem os campos vazios */
    public static function movement(Movement $movement): array
    {
        return self::compact([
            'id' => $movement->id,
            'devedor' => self::text($movement->member?->name, 60),
            'origem' => self::text($movement->origin?->name, 60),
            'categoria' => self::text($movement->category?->name, 60),
            'valor' => Money::of($movement->value)->format(),
            'data_compra' => self::date($movement->date_buy),
            'competencia' => self::period($movement->period),
            'parcela' => self::text($movement->installment, 20),
            'descricao' => self::text($movement->description),
        ]);
    }

    /** @return array<string, mixed> uma linha de `query_receipts`, sem os campos vazios */
    public static function receipt(Receipt $receipt): array
    {
        return self::compact([
            'id' => $receipt->id,
            'devedor' => self::text($receipt->member?->name, 60),
            'valor' => Money::of($receipt->value)->format(),
            'competencia' => self::period($receipt->period),
            'data_recebimento' => self::date($receipt->date_receipt),
            'descricao' => self::text($receipt->description),
        ]);
    }

    /**
     * Tira os `null`: campo vazio só gasta token. (`false` e `0` ficam: são informação.)
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public static function compact(array $fields): array
    {
        return array_filter($fields, static fn (mixed $value): bool => $value !== null);
    }
}
