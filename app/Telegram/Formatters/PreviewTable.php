<?php

namespace App\Telegram\Formatters;

/**
 * A tabela do preview, já com as colunas alinhadas, em texto puro (o escape de HTML é de quem a
 * coloca na mensagem, {@see PreviewDocument}).
 *
 * **Colunas que se repetem sobem para o cabeçalho.** Uma coluna marcada com `hoist` em que todas as
 * linhas têm o mesmo valor (inclusive "nenhum") não aparece na tabela: o valor vai em {@see self::$hoisted}
 * para a mensagem mostrar uma vez ("Devedor: Beatriz"). Assim a tabela de uma compra em 12 parcelas
 * fica só com parcela, período e valor, e cabe na largura do celular.
 */
final readonly class PreviewTable
{
    /**
     * @param  list<array{key: string, label: string, value: ?string}>  $hoisted  na ordem das colunas
     * @param  list<string>  $lines  uma por linha de dados, no mesmo alinhamento de `$header`
     */
    private function __construct(
        public array $hoisted,
        public string $header,
        public array $lines,
    ) {}

    /**
     * @param  list<PreviewColumn>  $columns
     * @param  list<array<string, ?string>>  $rows  o texto de cada célula pela chave da coluna; `null` = sem valor
     */
    public static function layout(array $columns, array $rows): self
    {
        $hoisted = [];
        $shown = [];

        foreach ($columns as $column) {
            if ($column->hoist && $rows !== [] && self::isConstant($column->key, $rows)) {
                $hoisted[] = ['key' => $column->key, 'label' => $column->label, 'value' => $rows[0][$column->key] ?? null];

                continue;
            }

            $shown[] = $column;
        }

        $cells = array_map(
            fn (array $row): array => array_map(fn (PreviewColumn $c): string => self::cell($row[$c->key] ?? null, $c), $shown),
            $rows,
        );

        $widths = [];

        foreach ($shown as $i => $column) {
            $widths[$i] = max([mb_strlen($column->label), ...array_map(fn (array $row): int => mb_strlen($row[$i]), $cells)]);
        }

        return new self(
            $hoisted,
            self::line(array_map(fn (PreviewColumn $c): string => $c->label, $shown), $shown, $widths),
            array_map(fn (array $row): string => self::line($row, $shown, $widths), $cells),
        );
    }

    /** @param  list<array<string, ?string>>  $rows */
    private static function isConstant(string $key, array $rows): bool
    {
        $first = $rows[0][$key] ?? null;

        foreach ($rows as $row) {
            if (($row[$key] ?? null) !== $first) {
                return false;
            }
        }

        return true;
    }

    private static function cell(?string $value, PreviewColumn $column): string
    {
        return $value === null ? '—' : PreviewText::cut($value, $column->max);
    }

    /**
     * @param  list<string>  $cells
     * @param  list<PreviewColumn>  $columns
     * @param  array<int, int>  $widths
     */
    private static function line(array $cells, array $columns, array $widths): string
    {
        $parts = [];

        foreach ($columns as $i => $column) {
            $parts[] = $column->right
                ? PreviewText::padLeft($cells[$i], $widths[$i])
                : PreviewText::padRight($cells[$i], $widths[$i]);
        }

        return rtrim(implode('  ', $parts));
    }
}
