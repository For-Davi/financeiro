<?php

namespace App\Domain\Legacy;

use Carbon\CarbonInterface;
use Illuminate\Database\Connection;
use RuntimeException;

/**
 * Relatório (Markdown) dos dados suspeitos de uma importação do legado, para revisão humana.
 *
 * O contexto de cada suspeito vem do banco LEGADO (só leitura), com os valores ORIGINAIS, antes
 * de qualquer normalização, e por isso funciona igual no --dry-run.
 *
 * 🔒 O arquivo leva DADOS REAIS (nomes, valores, descrições). Por isso: nunca é impresso no
 * console, é gravado só para o dono (0600, pasta 0700) e deve ficar fora do git (storage/backups).
 */
final class LegacySuspectReport
{
    private const COLUMN_TEXT_MAX = 80;

    private const RAW_MAX = 60;

    public function __construct(private readonly Connection $legacy) {}

    /** Grava o relatório em `$path` (cria a pasta se preciso), legível só pelo dono. */
    public function write(LegacyImportResult $result, string $path, CarbonInterface $generatedAt): void
    {
        $directory = dirname($path);

        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException("Não consegui criar a pasta {$directory}.");
        }

        $previous = umask(0077);

        try {
            $written = file_put_contents($path, $this->render($result, $generatedAt));
        } finally {
            umask($previous);
        }

        if ($written === false) {
            throw new RuntimeException("Não consegui gravar o relatório em {$path}.");
        }

        chmod($path, 0600);
    }

    public function render(LegacyImportResult $result, CarbonInterface $generatedAt): string
    {
        $rows = $this->fetchRows($result->suspects);
        $names = $this->fetchNames($rows);

        $out = [
            '# Relatório de suspeitos da importação do legado',
            '',
            '- Gerado em: '.$generatedAt->format('d/m/Y H:i:s').' ('.$generatedAt->getTimezone()->getName().')',
            '- Modo: '.($result->dryRun
                ? 'ENSAIO (--dry-run): nada foi gravado no banco novo'
                : 'IMPORTAÇÃO REAL: os dados abaixo já estão no banco novo'),
            '- Banco de origem: `'.$this->legacy->getDatabaseName().'`',
            '',
            '> ⚠️ **Este arquivo contém dados reais** (nomes, valores e descrições lidos do legado). '
                .'Fica em `storage/backups/`, fora do git. Não versione, não compartilhe e apague quando '
                .'terminar a revisão.',
            '',
            '## Resumo',
            '',
            '| Tabela | Lidas | Importadas |',
            '|---|---:|---:|',
        ];

        foreach ($result->tables as $table => $stat) {
            $out[] = "| {$table} | {$stat['read']} | {$stat['imported']} |";
        }

        $out[] = '';

        if ($result->suspects === []) {
            $out[] = 'Nenhum dado suspeito.';
        } else {
            $out[] = '| Tipo de suspeito | Qtd |';
            $out[] = '|---|---:|';

            $groups = $result->suspectsByType();

            foreach (SuspectType::cases() as $type) {
                if (isset($groups[$type->value])) {
                    $out[] = '| '.$type->label().' | '.count($groups[$type->value]).' |';
                }
            }

            foreach (SuspectType::cases() as $type) {
                if (! isset($groups[$type->value])) {
                    continue;
                }

                $out[] = '';
                $out[] = '## '.$type->label().' ('.count($groups[$type->value]).')';
                $out[] = '';
                $out[] = '**O que fazer:** '.$type->advice();
                $out[] = '';

                foreach ($groups[$type->value] as $suspect) {
                    $out[] = "- **{$suspect->table}#{$suspect->id}**: {$suspect->detail}";
                    $out[] = '  - Contexto (valores originais do legado): '.$this->context($suspect, $rows, $names);
                }
            }
        }

        $out[] = '';
        $out[] = '---';
        $out[] = '';
        $out[] = 'Este relatório reflete o legado no momento em que foi gerado. Para gerá-lo de novo sem alterar o banco novo: '
            .'`php artisan legacy:import --dry-run --fresh`.';

        return implode("\n", $out)."\n";
    }

    // ---------------------------------------------------------------------
    // Contexto vindo do legado
    // ---------------------------------------------------------------------

    /**
     * @param  list<LegacySuspect>  $suspects
     * @return array<string, array<int, array<string, mixed>>> linhas do legado por tabela e id
     */
    private function fetchRows(array $suspects): array
    {
        $wanted = [];

        foreach ($suspects as $suspect) {
            $wanted[$suspect->table][$suspect->id] = true;
        }

        $rows = [];

        foreach ($wanted as $table => $ids) {
            foreach (array_chunk(array_keys($ids), 500) as $chunk) {
                foreach ($this->legacy->table($table)->whereIn('id', $chunk)->get() as $row) {
                    $rows[$table][(int) $row->id] = (array) $row;
                }
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, array<int, array<string, mixed>>>  $rows
     * @return array<string, array<int, string>> nomes por tabela e id (members, origins, categories)
     */
    private function fetchNames(array $rows): array
    {
        $wanted = ['members' => [], 'origins' => [], 'categories' => []];

        foreach ($rows['movements'] ?? [] as $row) {
            $wanted['members'][$row['member_id'] ?? null] = true;
            $wanted['origins'][$row['origin_id'] ?? null] = true;
            $wanted['categories'][$row['category_id'] ?? null] = true;
        }

        foreach (['receipts', 'origins'] as $table) {
            foreach ($rows[$table] ?? [] as $row) {
                $wanted['members'][$row['member_id'] ?? null] = true;
            }
        }

        $names = [];

        foreach ($wanted as $table => $ids) {
            $ids = array_filter(array_keys($ids), fn ($id): bool => $id !== null && $id !== '');

            foreach (array_chunk($ids, 500) as $chunk) {
                foreach ($this->legacy->table($table)->whereIn('id', $chunk)->pluck('name', 'id') as $id => $name) {
                    $names[$table][(int) $id] = (string) $name;
                }
            }
        }

        return $names;
    }

    /**
     * @param  array<string, array<int, array<string, mixed>>>  $rows
     * @param  array<string, array<int, string>>  $names
     */
    private function context(LegacySuspect $suspect, array $rows, array $names): string
    {
        $row = $rows[$suspect->table][$suspect->id] ?? null;

        if ($row === null) {
            return '(linha não encontrada no legado: o banco de origem mudou desde a importação?)';
        }

        $parts = match ($suspect->table) {
            'movements' => [
                'membro '.$this->name($names, 'members', $row['member_id'] ?? null),
                'origem '.$this->name($names, 'origins', $row['origin_id'] ?? null),
                'categoria '.$this->name($names, 'categories', $row['category_id'] ?? null),
                'valor '.$this->money($row['value'] ?? null),
                'compra '.$this->raw($row['date_buy'] ?? null),
                'período '.$this->raw($row['period'] ?? null),
                'parcela '.$this->raw($row['installment'] ?? null),
                'grupo '.(($row['group_id'] ?? null) === null ? 'sem grupo' : $this->raw($row['group_id'])),
                'descrição '.$this->text($row['description'] ?? null),
            ],
            'receipts' => [
                'membro '.$this->name($names, 'members', $row['member_id'] ?? null),
                'valor '.$this->money($row['value'] ?? null),
                'período '.$this->raw($row['period'] ?? null),
                'recebido em '.$this->raw($row['date_receipt'] ?? null),
            ],
            'origins' => [
                'origem '.$this->text($row['name'] ?? null),
                'vencimento (payday) '.$this->raw($row['payday'] ?? null),
                'titular '.$this->name($names, 'members', $row['member_id'] ?? null),
            ],
            default => [],
        };

        return implode(' · ', $parts);
    }

    /** @param  array<string, array<int, string>>  $names */
    private function name(array $names, string $table, mixed $id): string
    {
        if ($id === null) {
            return '—';
        }

        $name = $names[$table][(int) $id] ?? null;

        return $name === null ? "(#{$id} inexistente)" : '“'.$this->oneLine($name, self::COLUMN_TEXT_MAX).'”';
    }

    /** Valor bruto entre crases (para enxergar espaços e vazios); `—` se nulo. */
    private function raw(mixed $value): string
    {
        if ($value === null) {
            return '—';
        }

        $text = $this->oneLine((string) $value, self::RAW_MAX);

        return $text === '' ? '`(vazio)`' : '`'.str_replace('`', "'", $text).'`';
    }

    private function text(mixed $value): string
    {
        $text = $value === null ? '' : $this->oneLine((string) $value, self::COLUMN_TEXT_MAX);

        return $text === '' ? '—' : "“{$text}”";
    }

    /** Só para exibir; o dado em si nunca passa por float. */
    private function money(mixed $value): string
    {
        return $value === null ? '—' : 'R$ '.number_format((float) $value, 2, ',', '.');
    }

    /** Uma linha só, sem quebras nem espaços repetidos, e com tamanho limitado. */
    private function oneLine(string $text, int $max): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

        return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1).'…' : $text;
    }
}
