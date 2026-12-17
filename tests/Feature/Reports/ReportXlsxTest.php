<?php

namespace Tests\Feature\Reports;

use App\Domain\Enums\ReportFormat;
use App\Domain\Enums\ReportType;
use App\Domain\Reports\DebtReport;
use App\Domain\Reports\ReportFilter;
use App\Domain\Reports\ReportXlsx;
use App\Domain\Services\ReportFiles;
use App\Domain\Services\ReportService;
use App\Domain\Support\Money;
use App\Domain\Support\Period;
use App\Models\Category;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use App\Models\Receipt;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;
use ZipArchive;

/**
 * A planilha XLSX do relatório de dívidas e a fábrica do documento (F4-02). Nomes e valores fictícios.
 * Lê o arquivo de volta com o leitor do OpenSpout e confere o XML cru (fórmula, formatos, painel fixo, filtro).
 */
class ReportXlsxTest extends TestCase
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

    private function relatorio(?ReportFilter $filtro = null, ReportType $tipo = ReportType::Debts): DebtReport
    {
        return app(ReportService::class)->report($tipo, $filtro ?? new ReportFilter, CarbonImmutable::parse('2026-12-11 14:30:00'));
    }

    private function xlsx(?ReportFilter $filtro = null, ReportType $tipo = ReportType::Debts): string
    {
        return app(ReportXlsx::class)->xlsx($this->relatorio($filtro, $tipo));
    }

    /**
     * @return array{abas: list<string>, linhas: list<list<mixed>>} as abas e as linhas da planilha (a 1ª é o cabeçalho), datas
     *                                                              como `dd/mm/aaaa`, vazio como `''` e todas as linhas com o mesmo número de colunas
     */
    private function ler(string $bytes): array
    {
        $caminho = $this->gravar($bytes);
        $leitor = new Reader;
        $leitor->open($caminho);

        $abas = [];
        $linhas = [];

        foreach ($leitor->getSheetIterator() as $aba) {
            $abas[] = $aba->getName();

            foreach ($aba->getRowIterator() as $linha) {
                $linhas[] = array_map(
                    static fn (mixed $v): mixed => $v instanceof DateTimeInterface ? $v->format('d/m/Y') : ($v ?? ''),
                    $linha->toArray(),
                );
            }
        }

        $leitor->close();
        unlink($caminho);

        $largura = $linhas === [] ? 0 : count($linhas[0]);

        return ['abas' => $abas, 'linhas' => array_map(static fn (array $l): array => array_pad($l, $largura, ''), $linhas)];
    }

    /** @return list<list<mixed>> só as linhas de dados */
    private function dados(string $bytes): array
    {
        return array_slice($this->ler($bytes)['linhas'], 1);
    }

    private function gravar(string $bytes): string
    {
        $caminho = (string) tempnam(sys_get_temp_dir(), 'teste-xlsx-');
        file_put_contents($caminho, $bytes);

        return $caminho;
    }

    /** O conteúdo de uma parte do zip do XLSX (`xl/worksheets/sheet1.xml`, `xl/styles.xml`…). */
    private function parte(string $bytes, string $nome): string
    {
        $caminho = $this->gravar($bytes);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($caminho));
        $conteudo = $zip->getFromName($nome);
        $zip->close();
        unlink($caminho);

        $this->assertIsString($conteudo, "a parte {$nome} existe no arquivo");

        return $conteudo;
    }

    public function test_e_um_xlsx_de_verdade_com_uma_aba_e_o_cabecalho(): void
    {
        $fulano = Member::factory()->create(['name' => 'Fulano']);
        $this->mov($fulano, Origin::factory()->create(), '10.00', '2027-01');

        $bytes = $this->xlsx();
        $lido = $this->ler($bytes);

        $this->assertStringStartsWith('PK', $bytes, 'um XLSX é um zip');
        $this->assertSame(['Dívidas'], $lido['abas']);
        $this->assertSame(['Devedor', 'Competência', 'Tipo', 'Data da compra', 'Recebido em', 'Descrição', 'Origem', 'Categoria', 'Vencimento', 'Parcela', 'Valor'], $lido['linhas'][0]);
        $this->assertSame(ReportXlsx::header(ReportType::Debts), $lido['linhas'][0]);
        $this->assertCount(2, $lido['linhas'], 'cabeçalho + 1 lançamento');
        $this->assertStringContainsString('Financeiro', $this->parte($bytes, 'docProps/core.xml'), 'o autor é o sistema, não "OpenSpout"');
        $this->assertStringContainsString('Relatório de Dívidas', $this->parte($bytes, 'docProps/core.xml'));
    }

    public function test_uma_linha_por_lancamento_e_por_recebimento_com_todos_os_campos(): void
    {
        $fulano = Member::factory()->create(['name' => 'Fulano']);
        $itau = Origin::factory()->create(['name' => 'Itaú', 'payday' => 5]);
        $mercado = Category::factory()->create(['name' => 'Mercado']);
        $this->mov($fulano, $itau, '1250.50', '2027-01', ['description' => 'Tênis', 'installment' => '4/6', 'date_buy' => '2026-10-05', 'category_id' => $mercado->id]);
        $this->rec($fulano, '250.50', '2027-01', ['description' => 'Pix', 'date_receipt' => '2026-12-20']);

        $linhas = $this->dados($this->xlsx());

        $this->assertCount(2, $linhas);
        // A competência é data (o dia 1º do mês): o leitor a devolve como `01/01/2027`; na planilha aparece `01/2027`.
        $this->assertEquals(['Fulano', '01/01/2027', 'Lançamento', '05/10/2026', '', 'Tênis', 'Itaú', 'Mercado', 5, '4/6', 1250.5], $linhas[0]);
        $this->assertEquals(['Fulano', '01/01/2027', 'Recebimento', '', '20/12/2026', 'Pix', '', '', '', '', 250.5], $linhas[1]);
    }

    public function test_a_data_da_compra_e_a_do_recebimento_tem_coluna_propria_e_a_competencia_ordena_por_ano(): void
    {
        $fulano = Member::factory()->create(['name' => 'Fulano']);
        $this->mov($fulano, null, '1.00', '2028-01', ['description' => 'ano que vem', 'date_buy' => '2026-12-31']);
        $this->mov($fulano, null, '2.00', '2027-12', ['description' => 'dezembro', 'date_buy' => '2026-11-01']);
        $this->rec($fulano, '3.00', '2027-12', ['description' => 'pix', 'date_receipt' => '2026-12-20']);

        $bytes = $this->xlsx();
        $lido = $this->ler($bytes);
        $cabecalho = $lido['linhas'][0];
        $compra = array_search('Data da compra', $cabecalho, true);
        $recebido = array_search('Recebido em', $cabecalho, true);
        $descricao = array_search('Descrição', $cabecalho, true);
        $porDescricao = array_column(array_slice($lido['linhas'], 1), null, $descricao);

        $this->assertSame('01/11/2026', $porDescricao['dezembro'][$compra], 'o lançamento traz a data da compra');
        $this->assertSame('', $porDescricao['dezembro'][$recebido], '…e a coluna do recebimento fica vazia');
        $this->assertSame('', $porDescricao['pix'][$compra], 'o recebimento não tem data de compra');
        $this->assertSame('20/12/2026', $porDescricao['pix'][$recebido]);

        // 12/2027 vem antes de 01/2028, o que um texto `01/2028` não garantiria; e a planilha mostra `mm/aaaa`.
        $this->assertSame(['dezembro', 'pix', 'ano que vem'], array_column(array_slice($lido['linhas'], 1), $descricao));
        $this->assertSame(['01/12/2027', '01/12/2027', '01/01/2028'], array_column(array_slice($lido['linhas'], 1), 1));
        $this->assertStringContainsString('mm/yyyy', $this->parte($bytes, 'xl/styles.xml'));
    }

    public function test_valor_e_numero_de_verdade_e_data_e_data_de_verdade_com_formato(): void
    {
        $fulano = Member::factory()->create(['name' => 'Fulano']);
        $this->mov($fulano, null, '1234567.80', '2027-01');
        $this->mov($fulano, null, '0.05', '2027-01');

        $bytes = $this->xlsx();
        $valores = array_column($this->dados($bytes), 10);

        sort($valores);
        $this->assertSame([0.05, 1234567.8], $valores, 'número, não texto: a planilha consegue somar');

        $estilos = $this->parte($bytes, 'xl/styles.xml');
        $this->assertNotFalse(simplexml_load_string($estilos), 'styles.xml é um XML válido (as aspas do formato foram escapadas)');
        $this->assertStringContainsString('R$', html_entity_decode($estilos));
        $this->assertStringContainsString('#,##0.00;[Red]-', html_entity_decode($estilos), 'negativo em vermelho');
        $this->assertStringContainsString('dd/mm/yyyy', $estilos);
        $this->assertStringContainsString('mm/yyyy', $estilos, 'a competência é data, mostrada mm/aaaa');
    }

    public function test_lancamento_sem_origem_e_sem_devedor_saem_com_o_rotulo(): void
    {
        $fulano = Member::factory()->create(['name' => 'Fulano']);
        $this->mov($fulano, null, '30.50', '2027-01', ['description' => 'órfão']);
        Movement::factory()->create(['member_id' => null, 'origin_id' => null, 'category_id' => null, 'value' => '7.00', 'period' => '2027-01', 'date_buy' => null, 'description' => 'sem dono', 'installment' => null]);

        $linhas = $this->dados($this->xlsx());

        $this->assertEquals(['Fulano', '01/01/2027', 'Lançamento', '02/12/2026', '', 'órfão', 'Sem origem', '', '', '1/1', 30.5], $linhas[0]);
        $this->assertEquals(['Sem devedor', '01/01/2027', 'Lançamento', '', '', 'sem dono', 'Sem origem', '', '', '', 7], $linhas[1], '"Sem devedor" vem por último');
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

        $descricoes = array_column($this->dados($this->xlsx()), 5);

        $this->assertSame(['ana jan', 'ana fev dia5', 'ana fev dia10', 'pix ana', 'zeca'], $descricoes);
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
        $linhas = $this->dados(app(ReportXlsx::class)->xlsx($relatorio));

        $lancamentos = '0.00';
        $recebimentos = '0.00';

        foreach ($linhas as $linha) {
            $valor = number_format((float) $linha[10], 2, '.', '');

            if ($linha[2] === ReportXlsx::MOVEMENT) {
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

        $lido = $this->ler($this->xlsx());

        $this->assertCount(1, $lido['linhas']);
        $this->assertSame(ReportXlsx::header(ReportType::Debts), $lido['linhas'][0]);
    }

    public function test_apagado_nao_entra_e_o_filtro_de_competencia_vale(): void
    {
        $fulano = Member::factory()->create(['name' => 'Fulano']);
        $this->mov($fulano, null, '1.00', '2027-01', ['description' => 'dentro']);
        $this->mov($fulano, null, '2.00', '2027-05', ['description' => 'fora']);
        $this->mov($fulano, null, '3.00', '2027-01', ['description' => 'apagado'])->delete();

        $filtro = new ReportFilter(memberId: $fulano->id, from: Period::parse('2027-01'), to: Period::parse('2027-02'));

        $this->assertSame(['dentro'], array_column($this->dados($this->xlsx($filtro)), 5));
    }

    public function test_cabecalho_fixo_filtro_e_colunas_largas(): void
    {
        $fulano = Member::factory()->create(['name' => 'Fulano']);
        $this->mov($fulano, null, '1.00', '2027-01');
        $this->mov($fulano, null, '2.00', '2027-01');

        $planilha = $this->parte($this->xlsx(), 'xl/worksheets/sheet1.xml');

        $this->assertMatchesRegularExpression('/<pane[^>]*ySplit="1"[^>]*state="frozen"|<pane[^>]*state="frozen"[^>]*ySplit="1"/', $planilha, 'a 1ª linha fica fixa');
        $this->assertStringContainsString('<autoFilter ref="A1:K3"', $planilha, 'filtro no cabeçalho e nas 2 linhas');
        $this->assertStringContainsString('<cols>', $planilha);
        $this->assertSame(11, substr_count($planilha, '<col '), 'uma largura por coluna');
    }

    /** 🔒 O OpenSpout transforma em fórmula o texto que começa com `=` quando a célula vem de `Cell::fromValue()`. */
    public function test_texto_que_viraria_formula_continua_sendo_texto(): void
    {
        $fulano = Member::factory()->create(['name' => '=Fulano']);
        $origem = Origin::factory()->create(['name' => '@cartao']);
        $categoria = Category::factory()->create(['name' => '+Mercado']);
        $this->mov($fulano, $origem, '1.00', '2027-01', ['description' => '=HYPERLINK("http://exemplo.invalid","clique")', 'category_id' => $categoria->id]);
        $this->mov($fulano, null, '2.00', '2027-01', ['description' => "\t=1+1"]);
        $this->mov($fulano, null, '3.00', '2027-01', ['description' => '-5 reais']);
        $this->mov($fulano, null, '4.00', '2027-01', ['description' => 'compra normal = ok']);
        $this->rec($fulano, '5.00', '2027-01', ['description' => '@SUM(A1:A9)']);

        $bytes = $this->xlsx();
        $porValor = [];

        foreach ($this->dados($bytes) as $linha) {
            $porValor[(string) $linha[10]] = $linha;
        }

        $this->assertSame('=Fulano', $porValor['1'][0], 'o texto é o que a pessoa digitou, sem apóstrofo');
        $this->assertSame('=HYPERLINK("http://exemplo.invalid","clique")', $porValor['1'][5]);
        $this->assertSame('@cartao', $porValor['1'][6]);
        $this->assertSame('+Mercado', $porValor['1'][7]);
        $this->assertSame('=1+1', $porValor['2'][5]);
        $this->assertSame('-5 reais', $porValor['3'][5]);
        $this->assertSame('compra normal = ok', $porValor['4'][5]);
        $this->assertSame('@SUM(A1:A9)', $porValor['5'][5]);

        $planilha = $this->parte($bytes, 'xl/worksheets/sheet1.xml');

        $this->assertStringNotContainsString('<f>', $planilha, 'nenhuma célula é fórmula');
        $this->assertStringNotContainsString('<f ', $planilha);
        $this->assertStringContainsString('t="inlineStr"><is><t>=Fulano</t>', $planilha, 'guardado como texto');
    }

    public function test_quebras_de_linha_e_tabs_viram_um_espaco_e_texto_estranho_nao_corrompe_o_arquivo(): void
    {
        $fulano = Member::factory()->create(['name' => 'Fulano']);
        $this->mov($fulano, null, '1.00', '2027-01', ['description' => "ele disse \"oi\"; tchau\r\nlinha 2\tcom tab"]);
        $this->mov($fulano, null, '2.00', '2027-01', ['description' => 'barra \\ invertida <b>&amp;</b> '."\x01".'controle']);

        $linhas = $this->dados($this->xlsx());

        $this->assertCount(2, $linhas);
        $this->assertSame('ele disse "oi"; tchau linha 2 com tab', $linhas[0][5]);
        $this->assertStringContainsString('barra \\ invertida <b>&amp;</b>', (string) $linhas[1][5], 'o texto vai como texto, nunca como XML');
    }

    public function test_texto_helper_trata_nulo_vazio_e_espacos(): void
    {
        $this->assertInstanceOf(EmptyCell::class, ReportXlsx::text(null));
        $this->assertInstanceOf(EmptyCell::class, ReportXlsx::text(''));
        $this->assertInstanceOf(EmptyCell::class, ReportXlsx::text("  \n\t "));

        $texto = ReportXlsx::text("  a \n\n b  ");
        $this->assertInstanceOf(StringCell::class, $texto);
        $this->assertSame('a b', $texto->getValue());

        $formula = ReportXlsx::text('  =1+1');
        $this->assertInstanceOf(StringCell::class, $formula, 'texto que começa com = é célula de TEXTO, nunca de fórmula');
        $this->assertSame('=1+1', $formula->getValue());

        $this->assertSame('a b', ReportXlsx::clean("  a \n\n b  "));
        $this->assertSame('', ReportXlsx::clean(null));
    }

    public function test_dinheiro_e_numero_com_formato_e_o_valor_grande_demais_para_o_double_vai_como_texto_exato(): void
    {
        $normal = ReportXlsx::money(Money::of('1250.50'));
        $this->assertInstanceOf(NumericCell::class, $normal);
        $this->assertSame(1250.5, $normal->getValue());
        $this->assertSame(ReportXlsx::MONEY_FORMAT, $normal->style?->format);

        $negativo = ReportXlsx::money(Money::of('-0.05'));
        $this->assertInstanceOf(NumericCell::class, $negativo);
        $this->assertSame(-0.05, $negativo->getValue());

        $limite = ReportXlsx::money(Money::of('999999999999.99'));
        $this->assertInstanceOf(NumericCell::class, $limite, '14 dígitos ainda cabem no double sem perder nada');
        $this->assertSame('999999999999.99', (string) $limite->getValue());

        $grande = ReportXlsx::money(Money::of('9999999999999.99'));
        $this->assertInstanceOf(StringCell::class, $grande, '15 dígitos: o double perderia o centavo');
        $this->assertSame('9999999999999,99', $grande->getValue());
    }

    public function test_a_fabrica_gera_pdf_e_xlsx_do_mesmo_relatorio_com_nome_e_legenda(): void
    {
        $fulano = Member::factory()->create(['name' => 'Fulano da Silva']);
        $this->mov($fulano, null, '10.00', '2027-01');
        $relatorio = $this->relatorio(new ReportFilter(memberId: $fulano->id, from: Period::parse('2027-01'), to: Period::parse('2027-12')));

        $pdf = app(ReportFiles::class)->make($relatorio, ReportFormat::Pdf);
        $xlsx = app(ReportFiles::class)->make($relatorio, ReportFormat::Xlsx);

        $this->assertSame('relatorio-de-dividas-fulano-da-silva-2027-01-a-2027-12.pdf', $pdf->filename);
        $this->assertSame('relatorio-de-dividas-fulano-da-silva-2027-01-a-2027-12.xlsx', $xlsx->filename);
        $this->assertStringStartsWith('%PDF-', $pdf->contents);
        $this->assertStringStartsWith('PK', $xlsx->contents);
        $this->assertSame(strlen($xlsx->contents), $xlsx->size());
        $this->assertSame('Relatório de Dívidas (PDF) · Fulano da Silva · 01/2027 a 12/2027', $pdf->caption);
        $this->assertSame('Relatório de Dívidas (XLSX) · Fulano da Silva · 01/2027 a 12/2027', $xlsx->caption);
        $this->assertSame('application/pdf', $pdf->format->mime());
        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $xlsx->format->mime());
        $this->assertSame('xlsx', $xlsx->format->extension());
        $this->assertSame('XLSX', $xlsx->format->label());
    }

    public function test_legenda_sem_devedor_e_sem_periodo_diz_todos_e_todas(): void
    {
        $legenda = ReportFiles::caption($this->relatorio(), ReportFormat::Xlsx);

        $this->assertSame('Relatório de Dívidas (XLSX) · todos os devedores · todas as competências', $legenda);
    }

    public function test_nome_do_arquivo_nunca_leva_caractere_perigoso_do_nome_do_devedor(): void
    {
        $estranho = Member::factory()->create(['name' => '../../etc/passwd; rm -rf "x"']);
        $this->mov($estranho, null, '1.00', '2027-01');

        $documento = app(ReportFiles::class)->make($this->relatorio(new ReportFilter(memberId: $estranho->id)), ReportFormat::Xlsx);

        $this->assertMatchesRegularExpression('/^[a-z0-9-]+\.xlsx$/', $documento->filename);
    }

    public function test_nao_deixa_arquivo_temporario_para_tras(): void
    {
        $this->mov(Member::factory()->create(['name' => 'Fulano']), null, '1.00', '2027-01');
        $antes = glob(sys_get_temp_dir().'/relatorio-*') ?: [];

        $this->xlsx();

        $this->assertSame(count($antes), count(glob(sys_get_temp_dir().'/relatorio-*') ?: []));
    }
}
