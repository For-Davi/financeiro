<?php

namespace Tests\Feature\Reports;

use App\Domain\Reports\DebtReport;
use App\Domain\Reports\ReportFilter;
use App\Domain\Reports\ReportPdf;
use App\Domain\Services\ReportService;
use App\Domain\Support\Period;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use App\Models\Receipt;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A view e o PDF do relatório de dívidas (F4-01). Nomes e valores fictícios. */
class ReportPdfTest extends TestCase
{
    use RefreshDatabase;

    private function mov(Member $m, ?Origin $o, string $valor, string $periodo, array $extra = []): Movement
    {
        return Movement::factory()->create($extra + ['member_id' => $m->id, 'origin_id' => $o?->id, 'value' => $valor, 'period' => $periodo, 'date_buy' => '2026-12-02', 'description' => null, 'installment' => '1/1']);
    }

    private function rec(Member $m, string $valor, string $periodo, array $extra = []): Receipt
    {
        return Receipt::factory()->create($extra + ['member_id' => $m->id, 'value' => $valor, 'period' => $periodo, 'date_receipt' => '2026-12-20', 'description' => null]);
    }

    private function relatorio(?ReportFilter $filtro = null): DebtReport
    {
        return app(ReportService::class)->debts($filtro ?? new ReportFilter, CarbonImmutable::parse('2026-12-11 14:30:00'));
    }

    private function html(?ReportFilter $filtro = null): string
    {
        return app(ReportPdf::class)->html($this->relatorio($filtro));
    }

    public function test_o_pdf_e_um_pdf_de_verdade_e_a_view_tem_o_titulo_certo(): void
    {
        $fulano = Member::factory()->create(['name' => 'Fulano']);
        $this->mov($fulano, Origin::factory()->create(), '10.00', '2027-01');
        $r = $this->relatorio();

        $bytes = app(ReportPdf::class)->pdf($r);

        $this->assertStringStartsWith('%PDF-', $bytes);
        $this->assertStringEndsWith('%%EOF', rtrim($bytes));
        $this->assertGreaterThan(1000, strlen($bytes));
        $this->assertLessThan(150_000, strlen($bytes), 'com subsetting da fonte o PDF pequeno fica na casa das dezenas de KB (sem ele passava de 800 KB)');

        $html = app(ReportPdf::class)->html($r);
        $this->assertStringContainsString('<title>Relatório de Dívidas</title>', $html);
        $this->assertStringNotContainsString('Divídas', $html, 'o título do legado tinha erro de digitação');
    }

    public function test_mostra_valores_competencias_datas_e_o_saldo_em_portugues(): void
    {
        $fulano = Member::factory()->create(['name' => 'Fulano']);
        $itau = Origin::factory()->create(['name' => 'Itaú', 'payday' => 5]);
        $this->mov($fulano, $itau, '1250.50', '2027-01', ['description' => 'Tênis', 'installment' => '4/6', 'date_buy' => '2026-10-05']);
        $this->rec($fulano, '250.50', '2027-01', ['description' => 'Pix', 'date_receipt' => '2026-12-20']);

        $html = $this->html();

        foreach (['Devedor: Fulano', 'Competência: 01/2027', 'Tênis', '4/6', 'Itaú', '05/10/2026', '20/12/2026', 'R$ 1.250,50', 'R$ 250,50', 'R$ 1.000,00', 'Saldo da competência 01/2027', 'gerado em 11/12/2026 14:30', 'Competências: <strong>todas</strong>'] as $trecho) {
            $this->assertStringContainsString($trecho, $html, $trecho);
        }
    }

    public function test_lancamento_sem_origem_e_listado_como_sem_origem(): void
    {
        $fulano = Member::factory()->create(['name' => 'Fulano']);
        $this->mov($fulano, null, '30.50', '2027-01', ['description' => 'órfão']);

        $html = $this->html();

        $this->assertStringContainsString('Sem origem', $html);
        $this->assertStringContainsString('órfão', $html);
        $this->assertStringContainsString('R$ 30,50', $html);
    }

    public function test_saldo_negativo_sai_com_sinal_e_na_classe_vermelha_e_o_positivo_nao(): void
    {
        $fulano = Member::factory()->create(['name' => 'Fulano']);
        $this->rec($fulano, '500.00', '2027-03');

        $html = $this->html();

        $this->assertStringContainsString('-R$ 500,00', $html);
        $this->assertSame(3, preg_match_all('/<td class="r\s+neg\s*"[^>]*>-R\$ 500,00<\/td>/', $html), 'a linha do resumo, o total do devedor e o saldo da competência');

        $positivo = Member::factory()->create(['name' => 'Positivo']);
        $this->mov($positivo, Origin::factory()->create(), '10.00', '2027-01');
        $this->assertDoesNotMatchRegularExpression('/neg\s*">R\$ 10,00/', $this->html(new ReportFilter($positivo->id)));
    }

    public function test_texto_do_banco_e_escapado_e_nunca_vira_html(): void
    {
        $fulano = Member::factory()->create(['name' => 'Fulano <b>negrito</b>']);
        $this->mov($fulano, Origin::factory()->create(['name' => '<i>Origem</i>']), '1.00', '2027-01', ['description' => '<script>alert(1)</script> <img src="http://exemplo.invalid/x.png"> & "aspas"']);

        $html = $this->html();

        // (palavras com mais de MAX_WORD letras ganham um espaço no fim, por isso conferimos o começo)
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script', $html);
        $this->assertStringContainsString('&lt;img src=&quot;http://exemplo.inva', $html);
        $this->assertStringContainsString('&lt;b&gt;negrito&lt;/b&gt;', $html);
        $this->assertStringContainsString('&lt;i&gt;Origem&lt;/i&gt;', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('<b>negrito', $html);
    }

    public function test_o_pdf_com_texto_hostil_e_gerado_sem_erro(): void
    {
        $fulano = Member::factory()->create(['name' => 'Fulano']);
        $this->mov($fulano, Origin::factory()->create(), '1.00', '2027-01', ['description' => '<?php system("id"); ?> <img src="http://127.0.0.1:9/x.png"> {{ 1+1 }} @php(1) '.str_repeat('é', 255)]);

        $this->assertStringStartsWith('%PDF-', app(ReportPdf::class)->pdf($this->relatorio()));
    }

    public function test_as_opcoes_de_seguranca_do_dompdf_ficam_desligadas(): void
    {
        $this->assertFalse(ReportPdf::OPTIONS['isRemoteEnabled']);
        $this->assertFalse(ReportPdf::OPTIONS['isPhpEnabled']);
        $this->assertTrue(ReportPdf::OPTIONS['isFontSubsettingEnabled']);
        $this->assertSame('DejaVu Sans', ReportPdf::OPTIONS['defaultFont']);
    }

    public function test_palavra_enorme_ganha_pontos_de_quebra_para_nao_ser_cortada(): void
    {
        $this->assertSame('', ReportPdf::breakable(null));
        $this->assertSame('', ReportPdf::breakable(''));
        $this->assertSame('Compra normal no mercado', ReportPdf::breakable('Compra normal no mercado'));

        $limite = str_repeat('a', ReportPdf::MAX_WORD);
        $this->assertSame($limite, ReportPdf::breakable($limite), 'no limite exato não mexe');
        $this->assertSame($limite.' b', ReportPdf::breakable($limite.'b'), 'um a mais já quebra');

        $longa = str_repeat('x', 200);
        $quebrada = ReportPdf::breakable($longa);
        $this->assertSame($longa, str_replace(' ', '', $quebrada), 'só insere espaços: nenhuma letra some');
        $this->assertLessThanOrEqual(ReportPdf::MAX_WORD, max(array_map('strlen', explode(' ', $quebrada))));

        $acentos = str_repeat('é', 60);
        $this->assertSame($acentos, str_replace(' ', '', ReportPdf::breakable($acentos)), 'multibyte não é partido no meio');
        $this->assertTrue(mb_check_encoding(ReportPdf::breakable($acentos), 'UTF-8'));

        $this->assertSame(ReportPdf::breakable($longa), ReportPdf::breakable(ReportPdf::breakable($longa)), 'aplicar de novo não muda');
    }

    public function test_a_view_mostra_a_descricao_longa_inteira(): void
    {
        $fulano = Member::factory()->create(['name' => 'Fulano']);
        $longa = str_repeat('x', 200);
        $this->mov($fulano, Origin::factory()->create(), '1.00', '2027-01', ['description' => $longa]);

        $html = $this->html();

        $this->assertStringNotContainsString($longa, $html, 'inteira e colada o dompdf cortaria');
        $this->assertSame(1, preg_match('/<td>((?:x+\s*)+)<\/td>/', $html, $celula));
        $this->assertSame(200, substr_count($celula[1], 'x'), 'mas as 200 letras estão lá, em pedaços');
        $this->assertGreaterThan(1, count(preg_split('/\s+/', trim($celula[1]))), 'e quebradas em mais de um pedaço');
    }

    public function test_relatorio_vazio_diz_que_nao_achou_nada_e_ainda_gera_o_pdf(): void
    {
        $filtro = new ReportFilter(null, Period::parse('2030-01'), Period::parse('2030-02'));

        $html = $this->html($filtro);

        $this->assertStringContainsString('Nenhum registro encontrado.', $html);
        $this->assertStringContainsString('01/2030 a 02/2030', $html);
        $this->assertStringNotContainsString('Resumo geral', $html);
        $this->assertStringStartsWith('%PDF-', app(ReportPdf::class)->pdf($this->relatorio($filtro)));
    }

    public function test_varios_devedores_ganham_resumo_geral_e_uma_pagina_para_cada_um_a_partir_do_segundo(): void
    {
        $origem = Origin::factory()->create();
        $this->mov(Member::factory()->create(['name' => 'Ana']), $origem, '10.00', '2027-01');
        $this->mov(Member::factory()->create(['name' => 'Beto']), $origem, '20.00', '2027-01');

        $html = $this->html();

        $this->assertStringContainsString('Resumo geral', $html);
        $this->assertSame(1, preg_match_all('/<div\s+class="new-page"\s*>/', $html), 'o 2º devedor começa outra página');
        $this->assertSame(1, preg_match_all('/<div\s*>\s*<h2 class="member">/', $html), 'o 1º devedor segue o resumo na mesma página, sem quebra');
        $this->assertStringContainsString('R$ 30,00', $html, 'o total geral');
    }

    public function test_um_devedor_so_nao_tem_resumo_geral(): void
    {
        $this->mov(Member::factory()->create(['name' => 'Ana']), Origin::factory()->create(), '10.00', '2027-01');

        $html = $this->html();

        $this->assertStringNotContainsString('Resumo geral', $html);
        $this->assertSame(0, preg_match_all('/class="new-page"/', $html));
        $this->assertStringContainsString('Resumo por competência', $html);
    }

    public function test_marca_o_devedor_arquivado(): void
    {
        $this->mov(Member::factory()->archived()->create(['name' => 'Antigo']), Origin::factory()->create(), '10.00', '2027-01');

        $this->assertStringContainsString('(arquivado)', $this->html());
    }

    public function test_nome_do_arquivo(): void
    {
        $pdf = app(ReportPdf::class);
        $filtro = fn (?int $id = null, ?string $de = null, ?string $ate = null): string => $pdf->filename($this->relatorio(new ReportFilter($id, $de ? Period::parse($de) : null, $ate ? Period::parse($ate) : null)));

        $this->assertSame('relatorio-de-dividas.pdf', $filtro());
        $this->assertSame('relatorio-de-dividas-2027-01-a-2027-12.pdf', $filtro(null, '2027-01', '2027-12'));
        $this->assertSame('relatorio-de-dividas-2027-03.pdf', $filtro(null, '2027-03', '2027-03'));
        $this->assertSame('relatorio-de-dividas-a-partir-de-2027-01.pdf', $filtro(null, '2027-01'));
        $this->assertSame('relatorio-de-dividas-ate-2027-12.pdf', $filtro(null, null, '2027-12'));

        $joao = Member::factory()->create(['name' => 'João da Silva / Çá']);
        $this->assertSame('relatorio-de-dividas-joao-da-silva-ca.pdf', $filtro($joao->id));
        $this->assertSame('relatorio-de-dividas-joao-da-silva-ca-2027-01-a-2027-12.pdf', $filtro($joao->id, '2027-01', '2027-12'));
    }
}
