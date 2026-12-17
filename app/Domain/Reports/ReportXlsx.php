<?php

namespace App\Domain\Reports;

use App\Domain\Enums\ReportLineKind;
use App\Domain\Enums\ReportType;
use App\Domain\Support\Money;
use App\Domain\Support\Period;
use Carbon\CarbonInterface;
use DateTimeImmutable;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\DateTimeCell;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Color;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\AutoFilter;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Properties;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use Throwable;

/**
 * O {@see DebtReport} numa planilha XLSX (OpenSpout): **uma linha por lançamento e por recebimento**, sem linhas de total
 * (um `SOMA` na planilha contaria o total duas vezes). O saldo fica no PDF e na resposta do bot.
 *
 * Feita para abrir direto no Excel e no LibreOffice: **valor é número de verdade** (formato `R$ 1.250,50`, e negativo em
 * vermelho), **data é data** (`dd/mm/aaaa`), cabeçalho em negrito, fixo no topo e com filtro, e colunas já largas. A
 * competência também é data de verdade (o dia 1º do mês, mostrada como `mm/aaaa`): como texto `01/2027` ela ordenaria
 * por mês e não por ano. `Tipo` diz se a linha é "Lançamento" ou "Recebimento"; o valor é sempre positivo.
 *
 * **Datas:** a da compra tem coluna própria ("Data da compra"). Em *Dívidas*, que mistura lançamentos e recebimentos,
 * o recebimento tem a sua ("Recebido em"), e cada linha preenche só a que é dela; o *Extrato*, que é uma linha do tempo,
 * segue com uma coluna só ("Data"), e "Tipo" diz o que ela é.
 *
 * 🔒 **Injeção de fórmula:** o OpenSpout transforma em **fórmula** qualquer texto que começa com `=` quando a célula é
 * criada por `Cell::fromValue()` ou `Row::fromValues()`. Descrição, origem e nomes vêm de quem digita, então **todo texto
 * entra por {@see StringCell}**, que o Excel guarda como texto e nunca avalia (testado). Quebras de linha e tabs viram um
 * espaço, para cada registro continuar numa linha só.
 *
 * Os cinco tipos ({@see ReportType}) saem do mesmo {@see DebtReport}, reagrupado pelo {@see ReportLayouts}.
 */
final class ReportXlsx
{
    /** `R$ 1.250,50`; negativo (saldo de quem pagou a mais) em vermelho. O separador sai conforme o idioma do Excel. */
    public const MONEY_FORMAT = '"R$" #,##0.00;[Red]-"R$" #,##0.00';

    public const DATE_FORMAT = 'dd/mm/yyyy';

    public const PERIOD_FORMAT = 'mm/yyyy';

    public const MOVEMENT = 'Lançamento';

    public const RECEIPT = 'Recebimento';

    /** O Excel guarda número como `double`, que só garante ~15 dígitos: o valor com mais que isso vai como texto exato. */
    private const MAX_NUMERIC_DIGITS = 14;

    /**
     * Os cabeçalhos de cada tipo, na ordem das colunas.
     *
     * @return list<string>
     */
    public static function header(ReportType $type): array
    {
        return match ($type) {
            ReportType::Debts => ['Devedor', 'Competência', 'Tipo', 'Data da compra', 'Recebido em', 'Descrição', 'Origem', 'Categoria', 'Vencimento', 'Parcela', 'Valor'],
            ReportType::Origin => ['Origem', 'Vencimento', 'Competência', 'Devedor', 'Data da compra', 'Descrição', 'Categoria', 'Parcela', 'Valor'],
            ReportType::Category => ['Categoria', 'Competência', 'Devedor', 'Data da compra', 'Descrição', 'Origem', 'Parcela', 'Valor'],
            ReportType::Statement => ['Data', 'Tipo', 'Devedor', 'Competência', 'Descrição', 'Origem', 'Categoria', 'Parcela', 'Valor'],
            ReportType::Balance => ['Devedor', 'Competência', 'Lançamentos', 'Recebimentos', 'Saldo'],
        };
    }

    /**
     * A largura de cada coluna (em caracteres), na mesma ordem do cabeçalho.
     *
     * @return list<int>
     */
    private static function widths(ReportType $type): array
    {
        return match ($type) {
            ReportType::Debts => [22, 13, 13, 16, 13, 36, 20, 18, 11, 9, 16],
            ReportType::Origin => [20, 11, 13, 22, 16, 36, 18, 9, 16],
            ReportType::Category => [20, 13, 22, 16, 36, 20, 9, 16],
            ReportType::Statement => [12, 13, 22, 13, 36, 20, 18, 9, 16],
            ReportType::Balance => [24, 13, 16, 16, 16],
        };
    }

    /** @return string os bytes do arquivo (um zip: começa com `PK`) */
    public function xlsx(DebtReport $report): string
    {
        $path = tempnam(sys_get_temp_dir(), 'relatorio-');

        if ($path === false) {
            throw new RuntimeException('Não foi possível criar o arquivo temporário da planilha.');
        }

        $writer = new Writer(new Options(properties: new Properties(
            title: $report->title(),
            application: 'Financeiro',
            creator: 'Financeiro',
            lastModifiedBy: 'Financeiro',
        )));

        try {
            $writer->openToFile($path);

            $sheet = $writer->getCurrentSheet();
            $sheet->setName($report->type->sheetName());

            foreach (self::widths($report->type) as $index => $width) {
                $sheet->setColumnWidth($width, $index + 1);
            }

            // Cabeçalho fixo no topo: precisa ser configurado antes da primeira linha.
            $sheet->setSheetView(new SheetView(freezeRow: 2));

            $writer->addRow($this->headerRow($report->type));

            $count = 1;

            foreach ($this->rows($report) as $row) {
                $writer->addRow($row);
                $count++;
            }

            $sheet->setAutoFilter(new AutoFilter(0, 1, count(self::header($report->type)) - 1, $count));
            $writer->close();

            $contents = file_get_contents($path);

            if ($contents === false) {
                throw new RuntimeException('Não foi possível ler a planilha gerada.');
            }

            return $contents;
        } catch (Throwable $e) {
            // O arquivo parcial não tem utilidade: fecha o que estiver aberto e deixa o erro subir.
            try {
                $writer->close();
            } catch (Throwable) {
            }

            throw $e;
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    /**
     * Um texto de usuário já seguro para a célula: numa linha só. Público para o teste de segurança.
     * Vira célula de **texto** ({@see StringCell}), nunca de fórmula; vazio vira célula vazia.
     */
    public static function text(?string $value): Cell
    {
        $clean = self::clean($value);

        return $clean === '' ? new EmptyCell(null) : new StringCell($clean);
    }

    /** O mesmo tratamento de {@see self::text()}, só o texto: espaços, tabs e quebras de linha viram um espaço só. */
    public static function clean(?string $value): string
    {
        if ($value === null) {
            return '';
        }

        return trim((string) (preg_replace('/\s+/u', ' ', $value) ?? $value));
    }

    /** Dinheiro como número de verdade com formato de moeda; valor grande demais para o `double` vai como texto exato. */
    public static function money(Money $value): Cell
    {
        $digits = strlen(str_replace(['-', '.'], '', $value->amount()));

        if ($digits > self::MAX_NUMERIC_DIGITS) {
            return new StringCell(str_replace('.', ',', $value->amount()));
        }

        return new NumericCell((float) $value->amount(), self::style(format: self::MONEY_FORMAT));
    }

    private static function date(?CarbonInterface $date): Cell
    {
        return $date === null
            ? new EmptyCell(null)
            : new DateTimeCell($date->toDateTimeImmutable(), self::style(format: self::DATE_FORMAT));
    }

    /** A competência como data (o dia 1º do mês) mostrada `mm/aaaa`: ordena por ano e depois mês, e o Excel filtra por ela. */
    private static function period(Period $period): Cell
    {
        return new DateTimeCell(new DateTimeImmutable($period->value().'-01'), self::style(format: self::PERIOD_FORMAT));
    }

    /** Um estilo com a mesma fonte do resto da planilha (sem isso o número sairia em Arial e o texto em Calibri). */
    private static function style(bool $bold = false, ?string $format = null, ?string $background = null): Style
    {
        return new Style(
            fontBold: $bold,
            fontSize: Options::DEFAULT_FONT_SIZE,
            fontName: Options::DEFAULT_FONT_NAME,
            backgroundColor: $background,
            format: $format,
        );
    }

    private static function integer(?int $value): Cell
    {
        return $value === null ? new EmptyCell(null) : new NumericCell($value);
    }

    private function headerRow(ReportType $type): Row
    {
        $style = self::style(bold: true, background: Color::rgb(238, 238, 238));

        return new Row(array_map(static fn (string $title): Cell => new StringCell($title, $style), self::header($type)));
    }

    /** @return iterable<Row> */
    private function rows(DebtReport $report): iterable
    {
        return match ($report->type) {
            ReportType::Debts => $this->debtRows($report),
            ReportType::Origin => $this->originRows($report),
            ReportType::Category => $this->categoryRows($report),
            ReportType::Statement => $this->statementRows($report),
            ReportType::Balance => $this->balanceRows($report),
        };
    }

    /** @return iterable<Row> */
    private function debtRows(DebtReport $report): iterable
    {
        foreach ($report->members as $member) {
            foreach ($member->periods as $period) {
                foreach ($period->movements as $line) {
                    yield new Row([
                        self::text($member->name),
                        self::period($period->period),
                        self::text(self::MOVEMENT),
                        self::date($line->dateBuy),
                        self::date(null),
                        self::text($line->description),
                        self::text($line->originName ?? 'Sem origem'),
                        self::text($line->categoryName),
                        self::integer($line->originPayday),
                        self::text($line->installment),
                        self::money($line->value),
                    ]);
                }

                foreach ($period->receipts as $line) {
                    yield new Row([
                        self::text($member->name),
                        self::period($period->period),
                        self::text(self::RECEIPT),
                        self::date(null),
                        self::date($line->dateReceipt),
                        self::text($line->description),
                        self::text(null),
                        self::text(null),
                        self::integer(null),
                        self::text(null),
                        self::money($line->value),
                    ]);
                }
            }
        }
    }

    /** @return iterable<Row> */
    private function originRows(DebtReport $report): iterable
    {
        foreach (ReportLayouts::byOrigin($report) as $group) {
            foreach ($group->periods as $period) {
                foreach ($period->lines as $line) {
                    yield new Row([
                        self::text($group->name),
                        self::integer($group->payday),
                        self::period($period->period),
                        self::text($line->memberName),
                        self::date($line->dateBuy),
                        self::text($line->description),
                        self::text($line->categoryName),
                        self::text($line->installment),
                        self::money($line->value),
                    ]);
                }
            }
        }
    }

    /** @return iterable<Row> */
    private function categoryRows(DebtReport $report): iterable
    {
        foreach (ReportLayouts::byCategory($report) as $group) {
            foreach ($group->periods as $period) {
                foreach ($period->lines as $line) {
                    yield new Row([
                        self::text($group->name),
                        self::period($period->period),
                        self::text($line->memberName),
                        self::date($line->dateBuy),
                        self::text($line->description),
                        self::text($line->originName ?? 'Sem origem'),
                        self::text($line->installment),
                        self::money($line->value),
                    ]);
                }
            }
        }
    }

    /** @return iterable<Row> */
    private function statementRows(DebtReport $report): iterable
    {
        foreach (ReportLayouts::statement($report) as $line) {
            yield new Row([
                self::date($line->date),
                self::text($line->kind === ReportLineKind::Movement ? self::MOVEMENT : self::RECEIPT),
                self::text($line->memberName),
                self::period($line->period),
                self::text($line->description),
                self::text($line->kind === ReportLineKind::Movement ? ($line->originName ?? 'Sem origem') : null),
                self::text($line->categoryName),
                self::text($line->installment),
                self::money($line->value),
            ]);
        }
    }

    /** @return iterable<Row> */
    private function balanceRows(DebtReport $report): iterable
    {
        foreach ($report->members as $member) {
            foreach ($member->periods as $period) {
                yield new Row([
                    self::text($member->name),
                    self::period($period->period),
                    self::money($period->totals->movements),
                    self::money($period->totals->receipts),
                    self::money($period->totals->balance()),
                ]);
            }
        }
    }
}
