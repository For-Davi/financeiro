<?php

namespace Tests\Feature\Reports;

use App\Domain\Enums\ReportFormat;
use App\Domain\Reports\DebtReport;
use App\Domain\Reports\ReportCsv;
use App\Domain\Reports\ReportFilter;
use App\Domain\Services\ReportFiles;
use App\Domain\Services\ReportService;
use App\Domain\Support\Period;
use App\Models\Category;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use App\Models\Receipt;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** O CSV do relatório de dívidas e a fábrica do documento (F4-02). Nomes e valores fictícios. */
class ReportCsvTest extends TestCase
{
    use RefreshDatabase;

    private function mov(Member $m, ?Origin $o, string $valor, string $periodo, array $extra = []): Movement
    {
        return Movement::factory()->create($extra + ['member_id' => $m->id, 'origin_id' => $o?->id, 'category_id' => null, 'value' => $valor, 'period' => $periodo, 'date_buy' => '2026-12-02', 'description' => null, 'installment' => '1/1']);
    }

    private function rec(Member $m, string $valor, string $periodo, array $extra = []): Receipt
    {
        return Receipt::factory()->create($extra + ['member_id' => $m->id, 'value' => $valor, 'period' => $periodo, 'date_receipt' => '2026-12-20', 'description' => null]);
    }

    private function relatorio(?ReportFilter $filtro = null): DebtReport
    {
        return app(ReportService::class)->debts($filtro ?? new ReportFilter, CarbonImmutable::parse('2026-12-11 14:30:00'));
    }

    /** @return list<list<string|null>> as linhas do CSV, já separadas em células (a 1ª é o cabeçalho) */
    private function linhas(string $csv): array
    {
        $this->assertStringStartsWith(ReportCsv::BOM, $csv);

        $stream = fopen('php://memory', 'r+b');
        fwrite($stream, substr($csv, strlen(ReportCsv::BOM)));
        rewind($stream);

        $linhas = [];

        while (($linha = fgetcsv($stream, null, ';', '"', '')) !== false) {
            $linhas[] = $linha;
        }

        fclose($stream);

        return $linhas;
    }

    private function csv(?ReportFilter $filtro = null): string
    {
        return app(ReportCsv::class)->csv($this->relatorio($filtro));
    }

    public function test_o_arquivo_tem_bom_cabecalho_e_fim_de_linha_crlf(): void
    {
        $fulano = Member::factory()->create(['name' => 'Fulano']);
        $this->mov($fulano, Origin::factory()->create(), '10.00', '2027-01');

        $csv = $this->csv();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertSame(
            "\xEF\xBB\xBFDevedor;Competência;Tipo;Data;Descrição;Origem;Categoria;Vencimento;Parcela;Valor\r\n",
            substr($csv, 0, strlen("\xEF\xBB\xBFDevedor;Competência;Tipo;Data;Descrição;Origem;Categoria;Vencimento;Parcela;Valor\r\n")),
        );
        $this->assertStringEndsWith("\r\n", $csv);
        $this->assertSame(0, substr_count(str_replace("\r\n", '', $csv), "\n"), 'toda quebra de linha é CRLF');
        $this->assertTrue(mb_check_encoding($csv, 'UTF-8'));
    }

    public function test_uma_linha_por_lancamento_e_por_recebimento_com_todos_os_campos(): void
    {
        $fulano = Member::factory()->create(['name' => 'Fulano']);
        $itau = Origin::factory()->create(['name' => 'Itaú', 'payday' => 5]);
        $mercado = Category::factory()->create(['name' => 'Mercado']);
        $this->mov($fulano, $itau, '1250.50', '2027-01', ['description' => 'Tênis', 'installment' => '4/6', 'date_buy' => '2026-10-05', 'category_id' => $mercado->id]);
        $this->rec($fulano, '250.50', '2027-01', ['description' => 'Pix', 'date_receipt' => '2026-12-20']);

        $linhas = $this->linhas($this->csv());

        $this->assertCount(3, $linhas, 'cabeçalho + 1 lançamento + 1 recebimento');
        $this->assertSame(['Fulano', '2027-01', 'Lançamento', '05/10/2026', 'Tênis', 'Itaú', 'Mercado', '5', '4/6', '1250,50'], $linhas[1]);
        $this->assertSame(['Fulano', '2027-01', 'Recebimento', '20/12/2026', 'Pix', '', '', '', '', '250,50'], $linhas[2]);
    }

    public function test_valor_sai_com_virgula_sem_milhar_e_sem_simbolo(): void
    {
        $fulano = Member::factory()->create(['name' => 'Fulano']);
        $this->mov($fulano, null, '1234567.80', '2027-01');
        $this->mov($fulano, null, '0.05', '2027-01');
        $this->mov($fulano, null, '100.00', '2027-01');

        $valores = array_column(array_slice($this->linhas($this->csv()), 1), 9);

        sort($valores);
        $this->assertSame(['0,05', '100,00', '1234567,80'], $valores);
    }

    public function test_lancamento_sem_origem_e_sem_devedor_saem_com_o_rotulo(): void
    {
        $fulano = Member::factory()->create(['name' => 'Fulano']);
        $this->mov($fulano, null, '30.50', '2027-01', ['description' => 'órfão']);
        Movement::factory()->create(['member_id' => null, 'origin_id' => null, 'category_id' => null, 'value' => '7.00', 'period' => '2027-01', 'date_buy' => null, 'description' => 'sem dono', 'installment' => null]);

        $linhas = $this->linhas($this->csv());

        $this->assertSame(['Fulano', '2027-01', 'Lançamento', '02/12/2026', 'órfão', 'Sem origem', '', '', '1/1', '30,50'], $linhas[1]);
        $this->assertSame(['Sem devedor', '2027-01', 'Lançamento', '', 'sem dono', 'Sem origem', '', '', '', '7,00'], $linhas[2], '"Sem devedor" vem por último');
    }

    public function test_a_ordem_e_devedor_competencia_vencimento_e_depois_os_recebimentos(): void
    {
        $zeca = Member::factory()->create(['name' => 'Zeca']);
        $ana = Member::factory()->create(['name' => 'Ana']);
        $dia10 = Origin::factory()->create(['name' => 'Banco A', 'payday' => 10]);
        $dia5 = Origin::factory()->create(['name' => 'Banco B', 'payday' => 5]);
        $this->mov($zeca, $dia5, '1.00', '2027-01', ['description' => 'zeca']);
        $this->mov($ana, $dia10, '2.00', '2027-02', ['description' => 'ana fev dia10']);
        $this->mov($ana, $dia5, '3.00', '2027-02', ['description' => 'ana fev dia5']);
        $this->mov($ana, $dia10, '4.00', '2027-01', ['description' => 'ana jan']);
        $this->rec($ana, '5.00', '2027-02', ['description' => 'pix ana']);

        $descricoes = array_column(array_slice($this->linhas($this->csv()), 1), 4);

        $this->assertSame(['ana jan', 'ana fev dia5', 'ana fev dia10', 'pix ana', 'zeca'], $descricoes, 'vencimento 5 antes do 10 (número, não texto) e o recebimento depois dos lançamentos da competência');
    }

    public function test_a_soma_das_linhas_fecha_com_o_total_do_relatorio(): void
    {
        $fulano = Member::factory()->create(['name' => 'Fulano']);
        $beatriz = Member::factory()->create(['name' => 'Beatriz']);
        $this->mov($fulano, null, '10.10', '2027-01');
        $this->mov($fulano, null, '20.20', '2027-02');
        $this->mov($beatriz, null, '0.03', '2027-02');
        $this->rec($fulano, '5.05', '2027-01');
        $this->rec($beatriz, '0.01', '2027-02');

        $relatorio = $this->relatorio();
        $linhas = array_slice($this->linhas(app(ReportCsv::class)->csv($relatorio)), 1);

        $lancamentos = '0.00';
        $recebimentos = '0.00';

        foreach ($linhas as $linha) {
            $valor = str_replace(',', '.', $linha[9]);

            if ($linha[2] === ReportCsv::MOVEMENT) {
                $lancamentos = bcadd($lancamentos, $valor, 2);
            } else {
                $recebimentos = bcadd($recebimentos, $valor, 2);
            }
        }

        $this->assertSame($relatorio->totals->movements->amount(), $lancamentos);
        $this->assertSame($relatorio->totals->receipts->amount(), $recebimentos);
        $this->assertCount($relatorio->totals->movementCount + $relatorio->totals->receiptCount, $linhas);
    }

    public function test_recorte_vazio_gera_so_o_cabecalho(): void
    {
        Member::factory()->create(['name' => 'Fulano']);

        $linhas = $this->linhas($this->csv());

        $this->assertCount(1, $linhas);
        $this->assertSame(ReportCsv::HEADER, $linhas[0]);
    }

    public function test_apagado_nao_entra_e_o_filtro_de_competencia_vale(): void
    {
        $fulano = Member::factory()->create(['name' => 'Fulano']);
        $this->mov($fulano, null, '1.00', '2027-01', ['description' => 'dentro']);
        $this->mov($fulano, null, '2.00', '2027-05', ['description' => 'fora']);
        $this->mov($fulano, null, '3.00', '2027-01', ['description' => 'apagado'])->delete();

        $filtro = new ReportFilter(memberId: $fulano->id, from: Period::parse('2027-01'), to: Period::parse('2027-02'));

        $descricoes = array_column(array_slice($this->linhas($this->csv($filtro)), 1), 4);

        $this->assertSame(['dentro'], $descricoes);
    }

    /** 🔒 Texto que começa com = + - @ viraria fórmula no Excel/Calc. */
    public function test_texto_que_viraria_formula_ganha_um_apostrofo(): void
    {
        $fulano = Member::factory()->create(['name' => '=Fulano']);
        $origem = Origin::factory()->create(['name' => '@cartao']);
        $categoria = Category::factory()->create(['name' => '+Mercado']);
        $this->mov($fulano, $origem, '1.00', '2027-01', ['description' => '=HYPERLINK("http://exemplo.invalid","clique")', 'category_id' => $categoria->id]);
        $this->mov($fulano, null, '2.00', '2027-01', ['description' => "\t=1+1"]);
        $this->mov($fulano, null, '3.00', '2027-01', ['description' => '-5 reais']);
        $this->mov($fulano, null, '4.00', '2027-01', ['description' => 'compra normal = ok']);
        $this->rec($fulano, '5.00', '2027-01', ['description' => '@SUM(A1:A9)']);

        $linhas = array_slice($this->linhas($this->csv()), 1);
        $porValor = [];

        foreach ($linhas as $linha) {
            $porValor[$linha[9]] = $linha;
        }

        $this->assertSame("'=Fulano", $porValor['1,00'][0]);
        $this->assertSame("'=HYPERLINK(\"http://exemplo.invalid\",\"clique\")", $porValor['1,00'][4]);
        $this->assertSame("'@cartao", $porValor['1,00'][5]);
        $this->assertSame("'+Mercado", $porValor['1,00'][6]);
        $this->assertSame("'=1+1", $porValor['2,00'][4], 'o tab na frente também some e o texto continua protegido');
        $this->assertSame("'-5 reais", $porValor['3,00'][4]);
        $this->assertSame('compra normal = ok', $porValor['4,00'][4], 'só o começo do texto importa');
        $this->assertSame("'@SUM(A1:A9)", $porValor['5,00'][4]);
    }

    public function test_texto_com_ponto_e_virgula_aspas_e_quebra_de_linha_continua_uma_linha_so(): void
    {
        $fulano = Member::factory()->create(['name' => 'Fulano']);
        $this->mov($fulano, null, '1.00', '2027-01', ['description' => "ele disse \"oi\"; tchau\r\nlinha 2\tcom tab"]);
        $this->mov($fulano, null, '2.00', '2027-01', ['description' => 'barra \\ invertida']);

        $csv = $this->csv();
        $linhas = $this->linhas($csv);

        $this->assertCount(3, $linhas);
        $this->assertSame('ele disse "oi"; tchau linha 2 com tab', $linhas[1][4]);
        $this->assertSame('barra \\ invertida', $linhas[2][4]);
        $this->assertSame(3, substr_count($csv, "\r\n"), 'cabeçalho + 2 registros, nenhuma quebra de linha dentro de célula');
    }

    public function test_texto_helper_trata_nulo_vazio_e_espacos(): void
    {
        $this->assertSame('', ReportCsv::text(null));
        $this->assertSame('', ReportCsv::text(''));
        $this->assertSame('', ReportCsv::text("  \n\t "));
        $this->assertSame('a b', ReportCsv::text("  a \n\n b  "));
        $this->assertSame("'=1", ReportCsv::text('  =1'));
    }

    public function test_a_fabrica_gera_pdf_e_csv_do_mesmo_relatorio_com_nome_e_legenda(): void
    {
        $fulano = Member::factory()->create(['name' => 'Fulano da Silva']);
        $this->mov($fulano, null, '10.00', '2027-01');
        $relatorio = app(ReportService::class)->debts(
            new ReportFilter(memberId: $fulano->id, from: Period::parse('2027-01'), to: Period::parse('2027-12')),
            CarbonImmutable::parse('2026-12-11 14:30:00'),
        );

        $pdf = app(ReportFiles::class)->make($relatorio, ReportFormat::Pdf);
        $csv = app(ReportFiles::class)->make($relatorio, ReportFormat::Csv);

        $this->assertSame('relatorio-de-dividas-fulano-da-silva-2027-01-a-2027-12.pdf', $pdf->filename);
        $this->assertSame('relatorio-de-dividas-fulano-da-silva-2027-01-a-2027-12.csv', $csv->filename);
        $this->assertStringStartsWith('%PDF-', $pdf->contents);
        $this->assertStringStartsWith(ReportCsv::BOM, $csv->contents);
        $this->assertSame(strlen($pdf->contents), $pdf->size());
        $this->assertSame('Relatório de Dívidas (PDF) · Fulano da Silva · 01/2027 a 12/2027', $pdf->caption);
        $this->assertSame('Relatório de Dívidas (CSV) · Fulano da Silva · 01/2027 a 12/2027', $csv->caption);
        $this->assertSame('application/pdf', $pdf->format->mime());
        $this->assertSame('text/csv', $csv->format->mime());
    }

    public function test_legenda_sem_devedor_e_sem_periodo_diz_todos_e_todas(): void
    {
        $legenda = ReportFiles::caption($this->relatorio(), ReportFormat::Csv);

        $this->assertSame('Relatório de Dívidas (CSV) · todos os devedores · todas as competências', $legenda);
    }

    public function test_nome_do_arquivo_nunca_leva_caractere_perigoso_do_nome_do_devedor(): void
    {
        $estranho = Member::factory()->create(['name' => '../../etc/passwd; rm -rf "x"']);
        $this->mov($estranho, null, '1.00', '2027-01');

        $documento = app(ReportFiles::class)->make(
            app(ReportService::class)->debts(new ReportFilter(memberId: $estranho->id)),
            ReportFormat::Csv,
        );

        $this->assertMatchesRegularExpression('/^[a-z0-9-]+\.csv$/', $documento->filename);
    }
}
