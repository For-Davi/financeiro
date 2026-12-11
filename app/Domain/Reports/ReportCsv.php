<?php

namespace App\Domain\Reports;

use App\Domain\Support\Money;
use RuntimeException;

/**
 * O {@see DebtReport} em CSV: **uma linha por lançamento e por recebimento**, sem linhas de total (um `SOMA` na planilha
 * contaria o total duas vezes). O saldo fica no PDF e na resposta do bot.
 *
 * Feito para abrir direto no Excel em português: separador `;`, UTF-8 **com BOM**, fim de linha CRLF e valor com vírgula
 * decimal e sem separador de milhar (`1250,50`, que a planilha lê como número). A competência sai como `AAAA-MM` (o
 * `01/2027` viraria data). `Tipo` diz se a linha é "Lançamento" ou "Recebimento"; o valor é sempre positivo.
 *
 * 🔒 **Injeção de fórmula:** texto que começa com `=`, `+`, `-` ou `@` é executado como fórmula pelo Excel e pelo Calc.
 * Descrição, origem e nomes vêm de quem digita, então toda célula de texto começa por `'` quando precisa
 * ({@see self::text()}). Quebras de linha e tabs viram um espaço, para cada registro continuar em uma linha só.
 */
final class ReportCsv
{
    public const SEPARATOR = ';';

    /** Marca de ordem de bytes UTF-8: sem ela o Excel lê o arquivo como ANSI e estraga os acentos. */
    public const BOM = "\xEF\xBB\xBF";

    public const HEADER = ['Devedor', 'Competência', 'Tipo', 'Data', 'Descrição', 'Origem', 'Categoria', 'Vencimento', 'Parcela', 'Valor'];

    public const MOVEMENT = 'Lançamento';

    public const RECEIPT = 'Recebimento';

    /** Os caracteres com que um texto vira fórmula numa planilha. */
    private const FORMULA_START = ['=', '+', '-', '@'];

    /** @return string o arquivo inteiro, começando pelo BOM */
    public function csv(DebtReport $report): string
    {
        $stream = fopen('php://temp', 'r+b');

        if ($stream === false) {
            throw new RuntimeException('Não foi possível montar o CSV em memória.');
        }

        $this->put($stream, self::HEADER);

        foreach ($report->members as $member) {
            foreach ($member->periods as $period) {
                foreach ($period->movements as $line) {
                    $this->put($stream, [
                        self::text($member->name),
                        $period->period->value(),
                        self::MOVEMENT,
                        $line->dateBuy?->format('d/m/Y') ?? '',
                        self::text($line->description),
                        self::text($line->originName ?? 'Sem origem'),
                        self::text($line->categoryName),
                        $line->originPayday === null ? '' : (string) $line->originPayday,
                        self::text($line->installment),
                        self::money($line->value),
                    ]);
                }

                foreach ($period->receipts as $line) {
                    $this->put($stream, [
                        self::text($member->name),
                        $period->period->value(),
                        self::RECEIPT,
                        $line->dateReceipt?->format('d/m/Y') ?? '',
                        self::text($line->description),
                        '',
                        '',
                        '',
                        '',
                        self::money($line->value),
                    ]);
                }
            }
        }

        rewind($stream);
        $contents = (string) stream_get_contents($stream);
        fclose($stream);

        return self::BOM.$contents;
    }

    /**
     * Um texto de usuário já seguro para a célula: numa linha só e sem poder virar fórmula.
     * Público para o teste de segurança e para os outros tipos de relatório da F4-02.
     */
    public static function text(?string $value): string
    {
        if ($value === null) {
            return '';
        }

        $clean = trim((string) (preg_replace('/\s+/u', ' ', $value) ?? $value));

        if ($clean === '') {
            return '';
        }

        return in_array($clean[0], self::FORMULA_START, true) ? "'".$clean : $clean;
    }

    /** `1250.50` → `1250,50`: a vírgula decimal, sem milhar e sem "R$", para a planilha ler como número. */
    public static function money(Money $value): string
    {
        return str_replace('.', ',', $value->amount());
    }

    /** @param  resource  $stream */
    private function put($stream, array $row): void
    {
        // Escape vazio: sem o "\" proprietário do PHP, que estraga texto com barra invertida.
        fputcsv($stream, $row, self::SEPARATOR, '"', '', "\r\n");
    }
}
