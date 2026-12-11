<?php

namespace App\Domain\Enums;

/**
 * Os tipos de relatório da seção 8.2 do PROJETO.md. Todos leem o mesmo conjunto de dados (devedor → competência →
 * linhas, do `ReportService`) e só mudam o recorte e o desenho:
 *
 * - `debts`: por devedor e, dentro dele, por competência (lançamentos, recebimentos e saldo). O do legado.
 * - `origin`: por origem (a fatura do cartão): origem → competência → compras. Só lançamentos.
 * - `category`: por categoria: categoria → competência → compras. Só lançamentos.
 * - `statement`: o extrato completo, tudo em ordem de data, lançamentos e recebimentos juntos.
 * - `balance`: o saldo geral: um resumo por devedor e por competência, sem as linhas.
 */
enum ReportType: string
{
    case Debts = 'debts';
    case Origin = 'origin';
    case Category = 'category';
    case Statement = 'statement';
    case Balance = 'balance';

    /** O título que aparece no arquivo, no cabeçalho do PDF e na legenda. */
    public function title(): string
    {
        return match ($this) {
            self::Debts => 'Relatório de Dívidas',
            self::Origin => 'Relatório por Origem',
            self::Category => 'Relatório por Categoria',
            self::Statement => 'Extrato Completo',
            self::Balance => 'Saldo Geral',
        };
    }

    /** O começo do nome do arquivo (o resto vem do devedor, da origem, da categoria e do período). */
    public function fileSlug(): string
    {
        return match ($this) {
            self::Debts => 'relatorio-de-dividas',
            self::Origin => 'relatorio-por-origem',
            self::Category => 'relatorio-por-categoria',
            self::Statement => 'extrato-completo',
            self::Balance => 'saldo-geral',
        };
    }

    /** O nome da aba da planilha (o Excel aceita até 31 caracteres e nenhum de `\ / ? * : [ ]`). */
    public function sheetName(): string
    {
        return match ($this) {
            self::Debts => 'Dívidas',
            self::Origin => 'Por origem',
            self::Category => 'Por categoria',
            self::Statement => 'Extrato',
            self::Balance => 'Saldo geral',
        };
    }

    /** Recebimentos entram? Recebimento não tem origem nem categoria, então esses dois relatórios só mostram lançamentos. */
    public function hasReceipts(): bool
    {
        return match ($this) {
            self::Origin, self::Category => false,
            default => true,
        };
    }

    /** Vale filtrar por origem e por categoria? Só nos relatórios que olham para o lançamento (e não para o devedor). */
    public function acceptsMovementFilters(): bool
    {
        return ! $this->hasReceipts();
    }

    /** Uma frase para o modelo escolher o tipo certo (vai na descrição da tool). */
    public function guidance(): string
    {
        return match ($this) {
            self::Debts => 'debts (padrão): por devedor e competência, com lançamentos, recebimentos e saldo',
            self::Origin => 'origin: por origem/fatura do cartão e competência, só as compras ("a fatura do nubank de janeiro")',
            self::Category => 'category: por categoria e competência, só as compras ("quanto foi em mercado")',
            self::Statement => 'statement: extrato completo, tudo em ordem de data, compras e recebimentos juntos',
            self::Balance => 'balance: saldo geral, só os totais por devedor e por competência, sem as linhas',
        };
    }
}
