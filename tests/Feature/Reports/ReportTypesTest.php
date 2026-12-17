<?php

namespace Tests\Feature\Reports;

use App\Domain\Enums\ReportFormat;
use App\Domain\Enums\ReportLineKind;
use App\Domain\Enums\ReportType;
use App\Domain\Reports\DebtReport;
use App\Domain\Reports\ReportFileName;
use App\Domain\Reports\ReportFilter;
use App\Domain\Reports\ReportLayouts;
use App\Domain\Reports\ReportPdf;
use App\Domain\Reports\ReportXlsx;
use App\Domain\Services\ReportFiles;
use App\Domain\Services\ReportService;
use App\Domain\Support\Period;
use App\Models\Category;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use App\Models\Receipt;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;
use ZipArchive;

/**
 * Os outros tipos de relatório da seção 8.2 (F4-02, rodada 2): por origem, por categoria, extrato e saldo geral.
 * Dados no `ReportService`, reagrupamento no `ReportLayouts`, desenho no PDF e na planilha. Só dados fictícios.
 */
class ReportTypesTest extends TestCase
{
    use RefreshDatabase;

    private Member $ana;

    private Member $beto;

    private Origin $nubank;

    private Origin $itau;

    private Category $mercado;

    private Category $lazer;

    /**
     * O cenário: Ana e Beto, duas origens (Nubank vence dia 10, Itaú dia 5), duas categorias, 7 lançamentos (um sem
     * origem e categoria), 2 recebimentos. Totais: lançamentos R$ 600,00 e recebimentos R$ 80,00.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->ana = Member::factory()->create(['name' => 'Ana']);
        $this->beto = Member::factory()->create(['name' => 'Beto']);
        $this->nubank = Origin::factory()->create(['name' => 'Nubank', 'payday' => 10]);
        $this->itau = Origin::factory()->create(['name' => 'Itaú', 'payday' => 5]);
        $this->mercado = Category::factory()->create(['name' => 'Mercado']);
        $this->lazer = Category::factory()->create(['name' => 'Lazer']);

        $this->mov($this->ana, $this->nubank, $this->mercado, '100.00', '2027-01', '2026-12-20', 'pão');
        $this->mov($this->beto, $this->nubank, $this->mercado, '50.00', '2027-01', '2026-12-05', 'leite');
        $this->mov($this->ana, $this->nubank, $this->lazer, '200.00', '2027-02', '2027-01-15', 'cinema');
        $this->mov($this->ana, $this->itau, $this->mercado, '30.00', '2027-01', '2026-12-10', 'arroz');
        $this->mov($this->beto, $this->itau, $this->lazer, '20.00', '2027-02', '2027-01-02', 'jogo');
        $this->mov($this->beto, $this->itau, null, '150.00', '2027-02', '2027-01-25', 'sem categoria');
        $this->mov($this->ana, null, null, '50.00', '2027-01', '2026-12-30', 'sem origem');

        $this->rec($this->ana, '50.00', '2027-01', '2027-01-05', 'pix da ana');
        $this->rec($this->beto, '30.00', '2027-02', '2027-02-03', 'pix do beto');
    }

    private function mov(Member $m, ?Origin $o, ?Category $c, string $valor, string $periodo, string $data, string $descricao): Movement
    {
        return Movement::factory()->create(['member_id' => $m->id, 'origin_id' => $o?->id, 'category_id' => $c?->id, 'value' => $valor, 'period' => $periodo, 'date_buy' => $data, 'description' => $descricao, 'installment' => '1/1']);
    }

    private function rec(Member $m, string $valor, string $periodo, string $data, string $descricao): Receipt
    {
        return Receipt::factory()->create(['member_id' => $m->id, 'value' => $valor, 'period' => $periodo, 'date_receipt' => $data, 'description' => $descricao]);
    }

    private function relatorio(ReportType $tipo, ?ReportFilter $filtro = null): DebtReport
    {
        return app(ReportService::class)->report($tipo, $filtro ?? new ReportFilter, CarbonImmutable::parse('2026-12-11 14:30:00'));
    }

    /** @return list<list<mixed>> as linhas de dados da planilha do tipo (sem o cabeçalho), datas `dd/mm/aaaa` */
    private function planilha(ReportType $tipo, ?ReportFilter $filtro = null): array
    {
        $bytes = app(ReportXlsx::class)->xlsx($this->relatorio($tipo, $filtro));
        $caminho = (string) tempnam(sys_get_temp_dir(), 'teste-xlsx-');
        file_put_contents($caminho, $bytes);

        $leitor = new Reader;
        $leitor->open($caminho);
        $linhas = [];

        foreach ($leitor->getSheetIterator() as $aba) {
            $this->assertSame($tipo->sheetName(), $aba->getName());

            foreach ($aba->getRowIterator() as $linha) {
                $linhas[] = array_map(
                    static fn (mixed $v): mixed => $v instanceof DateTimeInterface ? $v->format('d/m/Y') : ($v ?? ''),
                    array_pad($linha->toArray(), count(ReportXlsx::header($tipo)), ''),
                );
            }
        }

        $leitor->close();
        unlink($caminho);

        $this->assertSame(ReportXlsx::header($tipo), $linhas[0], 'o cabeçalho do tipo');

        return array_slice($linhas, 1);
    }

    private function html(ReportType $tipo, ?ReportFilter $filtro = null): string
    {
        return app(ReportPdf::class)->html($this->relatorio($tipo, $filtro));
    }

    // ── o tipo ─────────────────────────────────────────────────────────────────

    public function test_cada_tipo_tem_titulo_nome_de_arquivo_e_aba_diferentes_e_a_aba_cabe_no_excel(): void
    {
        $this->assertSame(['Relatório de Dívidas', 'Relatório por Origem', 'Relatório por Categoria', 'Extrato Completo', 'Saldo Geral'], array_map(fn (ReportType $t): string => $t->title(), ReportType::cases()));
        $this->assertSame(['relatorio-de-dividas', 'relatorio-por-origem', 'relatorio-por-categoria', 'extrato-completo', 'saldo-geral'], array_map(fn (ReportType $t): string => $t->fileSlug(), ReportType::cases()));
        $this->assertCount(5, array_unique(array_map(fn (ReportType $t): string => $t->sheetName(), ReportType::cases())));

        foreach (ReportType::cases() as $tipo) {
            $this->assertLessThanOrEqual(31, mb_strlen($tipo->sheetName()), 'o Excel aceita até 31 caracteres na aba');
            $this->assertDoesNotMatchRegularExpression('/[\\\\\/?*:\[\]]/', $tipo->sheetName());
            $this->assertNotSame('', $tipo->guidance());
        }
    }

    public function test_so_origem_e_categoria_deixam_de_fora_os_recebimentos_e_aceitam_filtro_de_movimento(): void
    {
        $this->assertTrue(ReportType::Debts->hasReceipts());
        $this->assertTrue(ReportType::Statement->hasReceipts());
        $this->assertTrue(ReportType::Balance->hasReceipts());
        $this->assertFalse(ReportType::Origin->hasReceipts());
        $this->assertFalse(ReportType::Category->hasReceipts());
        $this->assertTrue(ReportType::Origin->acceptsMovementFilters());
        $this->assertTrue(ReportType::Category->acceptsMovementFilters());
        $this->assertFalse(ReportType::Debts->acceptsMovementFilters());
        $this->assertFalse(ReportType::Statement->acceptsMovementFilters());
        $this->assertFalse(ReportType::Balance->acceptsMovementFilters());
    }

    // ── o serviço ──────────────────────────────────────────────────────────────

    public function test_relatorio_por_origem_e_por_categoria_nao_leem_recebimentos(): void
    {
        foreach ([ReportType::Origin, ReportType::Category] as $tipo) {
            $r = $this->relatorio($tipo);

            $this->assertSame(7, $r->totals->movementCount, $tipo->value);
            $this->assertSame(0, $r->totals->receiptCount, 'recebimento não tem origem nem categoria');
            $this->assertSame('600.00', $r->totals->movements->amount());
            $this->assertSame('0.00', $r->totals->receipts->amount());
        }
    }

    public function test_extrato_e_saldo_geral_leem_tudo_igual_ao_relatorio_de_dividas(): void
    {
        $dividas = $this->relatorio(ReportType::Debts);

        foreach ([ReportType::Statement, ReportType::Balance] as $tipo) {
            $r = $this->relatorio($tipo);

            $this->assertEquals($dividas->totals, $r->totals, $tipo->value);
            $this->assertSame('600.00', $r->totals->movements->amount());
            $this->assertSame('80.00', $r->totals->receipts->amount());
            $this->assertSame('520.00', $r->totals->balance()->amount());
        }
    }

    public function test_debts_continua_sendo_o_atalho_do_tipo_debts(): void
    {
        $this->assertEquals(
            $this->relatorio(ReportType::Debts),
            app(ReportService::class)->debts(new ReportFilter, CarbonImmutable::parse('2026-12-11 14:30:00')),
        );
        $this->assertSame(ReportType::Debts, $this->relatorio(ReportType::Debts)->type);
    }

    public function test_filtro_de_origem_e_de_categoria_valem_para_os_lancamentos(): void
    {
        $nubank = $this->relatorio(ReportType::Origin, new ReportFilter(originId: $this->nubank->id));

        $this->assertSame(3, $nubank->totals->movementCount);
        $this->assertSame('350.00', $nubank->totals->movements->amount());
        $this->assertSame('Nubank', $nubank->originName);
        $this->assertNull($nubank->categoryName);

        $mercadoDoNubank = $this->relatorio(ReportType::Category, new ReportFilter(originId: $this->nubank->id, categoryId: $this->mercado->id));

        $this->assertSame(2, $mercadoDoNubank->totals->movementCount);
        $this->assertSame('150.00', $mercadoDoNubank->totals->movements->amount());
        $this->assertSame('Mercado', $mercadoDoNubank->categoryName);
        $this->assertSame('Nubank', $mercadoDoNubank->originName);

        $betoNoItau = $this->relatorio(ReportType::Origin, new ReportFilter(memberId: $this->beto->id, originId: $this->itau->id, from: Period::parse('2027-02'), to: Period::parse('2027-02')));

        $this->assertSame('170.00', $betoNoItau->totals->movements->amount());
    }

    public function test_filtro_de_origem_ou_categoria_num_tipo_que_nao_o_aceita_e_erro_e_nao_e_ignorado(): void
    {
        foreach ([ReportType::Debts, ReportType::Statement, ReportType::Balance] as $tipo) {
            foreach ([new ReportFilter(originId: $this->nubank->id), new ReportFilter(categoryId: $this->mercado->id)] as $filtro) {
                try {
                    $this->relatorio($tipo, $filtro);
                    $this->fail("{$tipo->value} aceitou um filtro que não pode: os números do arquivo não bateriam com o pedido");
                } catch (InvalidArgumentException $e) {
                    $this->assertSame('O filtro de origem e o de categoria só valem nos relatórios por origem e por categoria.', $e->getMessage());
                }
            }
        }
    }

    public function test_origem_e_categoria_que_nao_existem_sao_erro(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Origem não encontrada.');

        $this->relatorio(ReportType::Origin, new ReportFilter(originId: 999_999));
    }

    public function test_categoria_que_nao_existe_e_erro(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Categoria não encontrada.');

        $this->relatorio(ReportType::Category, new ReportFilter(categoryId: 999_999));
    }

    public function test_o_limite_do_pdf_conta_so_o_que_cada_tipo_mostra(): void
    {
        // 7 lançamentos + 2 recebimentos = 9 linhas: por origem e por categoria só os 7 contam; o saldo geral não lista nada.
        $saiEm = fn (ReportType $tipo, ReportFormat $pedido = ReportFormat::Pdf): ReportFormat => ReportFiles::formatFor($this->relatorio($tipo), $pedido);

        config(['financeiro.reports.max_rows' => 7]);

        $this->assertSame(ReportFormat::Pdf, $saiEm(ReportType::Origin), 'exatamente no limite ainda é PDF');
        $this->assertSame(ReportFormat::Pdf, $saiEm(ReportType::Category));
        $this->assertSame(ReportFormat::Xlsx, $saiEm(ReportType::Debts));
        $this->assertSame(ReportFormat::Xlsx, $saiEm(ReportType::Statement));

        config(['financeiro.reports.max_rows' => 6]);

        $this->assertSame(ReportFormat::Xlsx, $saiEm(ReportType::Origin));
        $this->assertSame(ReportFormat::Pdf, $saiEm(ReportType::Balance), 'o saldo geral é sempre pequeno');
        $this->assertSame(ReportFormat::Xlsx, $saiEm(ReportType::Balance, ReportFormat::Xlsx));
    }

    public function test_pdf_grande_demais_sai_em_xlsx_com_o_motivo_na_legenda(): void
    {
        config(['financeiro.reports.max_rows' => 6]);

        $documento = app(ReportFiles::class)->make($this->relatorio(ReportType::Debts), ReportFormat::Pdf);

        $this->assertSame(ReportFormat::Xlsx, $documento->format);
        $this->assertStringEndsWith('.xlsx', $documento->filename);
        $this->assertStringStartsWith('PK', $documento->contents);
        $this->assertStringContainsString('Relatório de Dívidas (XLSX)', $documento->caption);
        $this->assertStringContainsString('O PDF vai até 6 linhas', $documento->caption);

        $pedidoEmXlsx = app(ReportFiles::class)->make($this->relatorio(ReportType::Debts), ReportFormat::Xlsx);

        $this->assertStringNotContainsString('O PDF vai até', $pedidoEmXlsx->caption, 'quem pediu XLSX não precisa do aviso');
    }

    public function test_apagado_nao_entra_em_nenhum_tipo(): void
    {
        Movement::query()->where('description', 'pão')->first()->delete();
        Receipt::query()->where('description', 'pix da ana')->first()->delete();

        foreach (ReportType::cases() as $tipo) {
            $r = $this->relatorio($tipo);

            $this->assertSame(6, $r->totals->movementCount, $tipo->value);
            $this->assertSame($tipo->hasReceipts() ? 1 : 0, $r->totals->receiptCount, $tipo->value);
        }
    }

    // ── o reagrupamento ────────────────────────────────────────────────────────

    public function test_por_origem_ordena_pelo_vencimento_numero_e_deixa_sem_origem_por_ultimo(): void
    {
        $grupos = ReportLayouts::byOrigin($this->relatorio(ReportType::Origin));

        $this->assertSame(['Itaú', 'Nubank', 'Sem origem'], array_map(fn ($g) => $g->name, $grupos), 'vencimento 5 antes do 10 (número, não texto) e "sem origem" por último');
        $this->assertSame([5, 10, null], array_map(fn ($g) => $g->payday, $grupos));
        $this->assertSame([$this->itau->id, $this->nubank->id, null], array_map(fn ($g) => $g->id, $grupos));
        $this->assertSame([3, 3, 1], array_map(fn ($g) => $g->count, $grupos));
        $this->assertSame(['200.00', '350.00', '50.00'], array_map(fn ($g) => $g->total->amount(), $grupos));
    }

    public function test_por_categoria_ordena_pelo_nome_sem_acento_e_deixa_sem_categoria_por_ultimo(): void
    {
        $grupos = ReportLayouts::byCategory($this->relatorio(ReportType::Category));

        $this->assertSame(['Lazer', 'Mercado', 'Sem categoria'], array_map(fn ($g) => $g->name, $grupos));
        $this->assertSame([null, null, null], array_map(fn ($g) => $g->payday, $grupos), 'categoria não tem vencimento');
        $this->assertSame(['220.00', '180.00', '200.00'], array_map(fn ($g) => $g->total->amount(), $grupos));
    }

    public function test_dentro_do_grupo_as_competencias_vao_da_mais_antiga_para_a_mais_nova_e_as_compras_por_data(): void
    {
        $nubank = ReportLayouts::byOrigin($this->relatorio(ReportType::Origin))[1];

        $this->assertSame(['2027-01', '2027-02'], array_map(fn ($p) => $p->period->value(), $nubank->periods));

        $janeiro = $nubank->periods[0];

        $this->assertSame(['leite', 'pão'], array_map(fn ($l) => $l->description, $janeiro->lines), 'por data da compra: 05/12 antes de 20/12');
        $this->assertSame(['Beto', 'Ana'], array_map(fn ($l) => $l->memberName, $janeiro->lines), 'cada compra leva o devedor dela');
        $this->assertSame('150.00', $janeiro->total->amount());
        $this->assertSame(2, $janeiro->count);
    }

    public function test_a_soma_dos_grupos_e_das_competencias_fecha_com_o_total_do_relatorio(): void
    {
        foreach ([ReportType::Origin, ReportType::Category] as $tipo) {
            $r = $this->relatorio($tipo);
            $grupos = ReportLayouts::groups($r);
            $soma = '0.00';
            $contagem = 0;

            foreach ($grupos as $grupo) {
                $somaDoGrupo = '0.00';

                foreach ($grupo->periods as $periodo) {
                    $somaDasLinhas = array_reduce($periodo->lines, fn (string $c, $l): string => bcadd($c, $l->value->amount(), 2), '0.00');

                    $this->assertSame($somaDasLinhas, $periodo->total->amount(), "o total da competência é a soma das linhas ({$tipo->value})");
                    $this->assertCount($periodo->count, $periodo->lines);
                    $somaDoGrupo = bcadd($somaDoGrupo, $periodo->total->amount(), 2);
                }

                $this->assertSame($somaDoGrupo, $grupo->total->amount());
                $soma = bcadd($soma, $grupo->total->amount(), 2);
                $contagem += $grupo->count;
            }

            $this->assertSame($r->totals->movements->amount(), $soma, $tipo->value);
            $this->assertSame($r->totals->movementCount, $contagem);
        }
    }

    public function test_groups_so_existe_para_origem_e_categoria(): void
    {
        $this->assertCount(3, ReportLayouts::groups($this->relatorio(ReportType::Origin)));
        $this->assertCount(3, ReportLayouts::groups($this->relatorio(ReportType::Category)));
        $this->assertSame([], ReportLayouts::groups($this->relatorio(ReportType::Debts)));
        $this->assertSame([], ReportLayouts::groups($this->relatorio(ReportType::Statement)));
        $this->assertSame([], ReportLayouts::groups($this->relatorio(ReportType::Balance)));
    }

    public function test_dois_cadastros_com_o_mesmo_nome_nao_se_misturam(): void
    {
        $outro = Origin::factory()->create(['name' => 'Nubank', 'payday' => 20]);
        $this->mov($this->ana, $outro, null, '1.00', '2027-01', '2026-12-01', 'homônimo');

        $nomes = array_map(fn ($g) => $g->name.'/'.$g->payday, ReportLayouts::byOrigin($this->relatorio(ReportType::Origin)));

        $this->assertSame(['Itaú/5', 'Nubank/10', 'Nubank/20', 'Sem origem/'], $nomes);
    }

    public function test_por_origem_o_vencimento_manda_na_ordem_e_origem_sem_vencimento_vem_depois_das_que_tem(): void
    {
        // "Agora" vence dia 15: pelo nome viria primeiro; pelo vencimento vem depois de Itaú (5) e Nubank (10).
        $agora = Origin::factory()->create(['name' => 'Agora', 'payday' => 15]);
        $dinheiro = Origin::factory()->create(['name' => 'Dinheiro', 'payday' => null]);
        $this->mov($this->ana, $agora, null, '1.00', '2027-01', '2026-12-01', 'a');
        $this->mov($this->ana, $dinheiro, null, '2.00', '2027-01', '2026-12-01', 'd');

        $this->assertSame(
            ['Itaú', 'Nubank', 'Agora', 'Dinheiro', 'Sem origem'],
            array_map(fn ($g) => $g->name, ReportLayouts::byOrigin($this->relatorio(ReportType::Origin))),
            'pelo vencimento (número); sem vencimento depois de quem tem; "sem origem" por último',
        );
    }

    public function test_por_categoria_a_ordem_ignora_acento_e_caixa(): void
    {
        $agua = Category::factory()->create(['name' => 'Água']);
        $bebidas = Category::factory()->create(['name' => 'bebidas']);
        $this->mov($this->ana, null, $agua, '1.00', '2027-01', '2026-12-01', 'a');
        $this->mov($this->ana, null, $bebidas, '2.00', '2027-01', '2026-12-01', 'b');

        $this->assertSame(
            ['Água', 'bebidas', 'Lazer', 'Mercado', 'Sem categoria'],
            array_map(fn ($g) => $g->name, ReportLayouts::byCategory($this->relatorio(ReportType::Category))),
            'sem normalizar, "Água" iria para o fim e "bebidas" para depois de "Lazer"',
        );
    }

    public function test_desempates_competencia_antiga_de_devedor_posterior_e_compra_sem_data(): void
    {
        // Mesmo dia, mesma origem e competência: Beto foi lançado antes (id menor), mas Ana vem primeiro pelo nome.
        $this->mov($this->beto, $this->nubank, null, '7.00', '2027-03', '2027-03-10', 'beto no mesmo dia');
        $this->mov($this->ana, $this->nubank, null, '8.00', '2027-03', '2027-03-10', 'ana no mesmo dia');
        // Competência mais antiga que as da Ana, mas de um devedor que só aparece depois dela.
        $this->mov($this->beto, $this->nubank, null, '9.00', '2026-12', '2026-11-20', 'dezembro');
        // Compra sem data (o legado tem): vai depois das que têm.
        Movement::factory()->create([
            'member_id' => $this->ana->id, 'origin_id' => $this->itau->id, 'category_id' => null, 'value' => '3.00',
            'period' => '2027-01', 'date_buy' => null, 'description' => 'sem data', 'installment' => '1/1',
        ]);

        $descricoes = array_map(fn ($l) => $l->description, ReportLayouts::statement($this->relatorio(ReportType::Statement)));

        $this->assertSame('sem data', end($descricoes), 'sem data vai por último no extrato');
        $this->assertLessThan(
            array_search('beto no mesmo dia', $descricoes, true),
            array_search('ana no mesmo dia', $descricoes, true),
            'mesmo dia e mesmo tipo: pelo nome do devedor, não pela ordem de lançamento',
        );

        $grupos = ReportLayouts::byOrigin($this->relatorio(ReportType::Origin));
        $nubank = array_values(array_filter($grupos, fn ($g) => $g->name === 'Nubank'))[0];
        $itau = array_values(array_filter($grupos, fn ($g) => $g->name === 'Itaú'))[0];

        $this->assertSame(['2026-12', '2027-01', '2027-02', '2027-03'], array_map(fn ($p) => $p->period->value(), $nubank->periods), 'competências em ordem, não na ordem em que os devedores aparecem');
        $this->assertSame(['ana no mesmo dia', 'beto no mesmo dia'], array_map(fn ($l) => $l->description, $nubank->periods[3]->lines), 'no grupo também: devedor pelo nome');
        $this->assertSame(['arroz', 'sem data'], array_map(fn ($l) => $l->description, $itau->periods[0]->lines), 'sem data por último no grupo');
    }

    public function test_extrato_em_ordem_de_data_com_o_lancamento_antes_do_recebimento_no_mesmo_dia(): void
    {
        $this->rec($this->ana, '5.00', '2027-01', '2026-12-20', 'recebido no mesmo dia da compra do pão');

        $linhas = ReportLayouts::statement($this->relatorio(ReportType::Statement));

        $this->assertSame(
            ['leite', 'arroz', 'pão', 'recebido no mesmo dia da compra do pão', 'sem origem', 'jogo', 'pix da ana', 'cinema', 'sem categoria', 'pix do beto'],
            array_map(fn ($l) => $l->description, $linhas),
        );
        $this->assertCount(10, $linhas);
    }

    public function test_extrato_marca_o_tipo_o_devedor_e_a_competencia_de_cada_linha(): void
    {
        $linhas = ReportLayouts::statement($this->relatorio(ReportType::Statement));
        $pix = array_values(array_filter($linhas, fn ($l) => $l->description === 'pix da ana'))[0];
        $pao = array_values(array_filter($linhas, fn ($l) => $l->description === 'pão'))[0];

        $this->assertSame(ReportLineKind::Receipt, $pix->kind);
        $this->assertSame('Ana', $pix->memberName);
        $this->assertSame('2027-01', $pix->period->value());
        $this->assertSame('50.00', $pix->value->amount());
        $this->assertNull($pix->originName, 'recebimento não tem origem');

        $this->assertSame(ReportLineKind::Movement, $pao->kind);
        $this->assertSame('Nubank', $pao->originName);
        $this->assertSame('Mercado', $pao->categoryName);
    }

    // ── a planilha de cada tipo ────────────────────────────────────────────────

    public function test_planilha_por_origem(): void
    {
        $linhas = $this->planilha(ReportType::Origin);

        $this->assertCount(7, $linhas);
        // Origem, Vencimento, Competência (data, dia 1), Devedor, Data da compra, Descrição, Categoria, Parcela, Valor
        $this->assertEquals(['Itaú', 5, '01/01/2027', 'Ana', '10/12/2026', 'arroz', 'Mercado', '1/1', 30], $linhas[0]);
        $this->assertEquals(['Itaú', 5, '01/02/2027', 'Beto', '02/01/2027', 'jogo', 'Lazer', '1/1', 20], $linhas[1]);
        $this->assertEquals(['Sem origem', '', '01/01/2027', 'Ana', '30/12/2026', 'sem origem', '', '1/1', 50], $linhas[6]);
        $this->assertSame(['Itaú', 'Itaú', 'Itaú', 'Nubank', 'Nubank', 'Nubank', 'Sem origem'], array_column($linhas, 0));
    }

    public function test_planilha_por_categoria(): void
    {
        $linhas = $this->planilha(ReportType::Category);

        $this->assertCount(7, $linhas);
        // Categoria, Competência (data, dia 1), Devedor, Data da compra, Descrição, Origem, Parcela, Valor
        $this->assertEquals(['Lazer', '01/02/2027', 'Beto', '02/01/2027', 'jogo', 'Itaú', '1/1', 20], $linhas[0]);
        $this->assertEquals(['Sem categoria', '01/01/2027', 'Ana', '30/12/2026', 'sem origem', 'Sem origem', '1/1', 50], $linhas[5], 'uma compra sem origem e sem categoria aparece nas duas coisas');
        $this->assertEquals(['Sem categoria', '01/02/2027', 'Beto', '25/01/2027', 'sem categoria', 'Itaú', '1/1', 150], $linhas[6]);
        $this->assertSame(['Lazer', 'Lazer', 'Mercado', 'Mercado', 'Mercado', 'Sem categoria', 'Sem categoria'], array_column($linhas, 0));
    }

    public function test_planilha_do_extrato(): void
    {
        $linhas = $this->planilha(ReportType::Statement);

        $this->assertCount(9, $linhas);
        // Data (a da compra, ou a do recebimento), Tipo, Devedor, Competência (data, dia 1), Descrição, Origem, Categoria, Parcela, Valor
        $this->assertEquals(['05/12/2026', 'Lançamento', 'Beto', '01/01/2027', 'leite', 'Nubank', 'Mercado', '1/1', 50], $linhas[0]);
        $this->assertEquals(['05/01/2027', 'Recebimento', 'Ana', '01/01/2027', 'pix da ana', '', '', '', 50], $linhas[5]);
        $this->assertSame('Lançamento', $linhas[6][1], 'cinema, depois do recebimento: a ordem é só pela data');
        $this->assertSame(7, count(array_filter($linhas, fn (array $l): bool => $l[1] === 'Lançamento')));
        $this->assertSame(2, count(array_filter($linhas, fn (array $l): bool => $l[1] === 'Recebimento')));
        $this->assertSame('Sem origem', array_values(array_filter($linhas, fn (array $l): bool => $l[4] === 'sem origem'))[0][5]);
    }

    public function test_planilha_do_saldo_geral_tem_uma_linha_por_devedor_e_competencia(): void
    {
        $linhas = $this->planilha(ReportType::Balance);

        // Devedor, Competência (data, dia 1), Lançamentos, Recebimentos, Saldo
        $this->assertEquals([
            ['Ana', '01/01/2027', 180, 50, 130],
            ['Ana', '01/02/2027', 200, 0, 200],
            ['Beto', '01/01/2027', 50, 0, 50],
            ['Beto', '01/02/2027', 170, 30, 140],
        ], $linhas);
    }

    public function test_planilha_de_todos_os_tipos_soma_o_mesmo_total(): void
    {
        $somar = function (ReportType $tipo, int $colunaDoValor, ?int $colunaDoTipo = null): array {
            $lancamentos = '0.00';
            $recebimentos = '0.00';

            foreach ($this->planilha($tipo) as $linha) {
                $valor = number_format((float) $linha[$colunaDoValor], 2, '.', '');

                if ($colunaDoTipo !== null && $linha[$colunaDoTipo] === ReportXlsx::RECEIPT) {
                    $recebimentos = bcadd($recebimentos, $valor, 2);
                } else {
                    $lancamentos = bcadd($lancamentos, $valor, 2);
                }
            }

            return [$lancamentos, $recebimentos];
        };

        $this->assertSame(['600.00', '80.00'], $somar(ReportType::Debts, 10, 2));
        $this->assertSame(['600.00', '80.00'], $somar(ReportType::Statement, 8, 1));
        $this->assertSame(['600.00', '0.00'], $somar(ReportType::Origin, 8));
        $this->assertSame(['600.00', '0.00'], $somar(ReportType::Category, 7));
    }

    public function test_planilha_com_filtro_de_origem_so_tem_as_compras_dela(): void
    {
        $linhas = $this->planilha(ReportType::Origin, new ReportFilter(originId: $this->nubank->id, from: Period::parse('2027-01'), to: Period::parse('2027-01')));

        $this->assertSame(['leite', 'pão'], array_column($linhas, 5), 'por data da compra');
        $this->assertSame(['Nubank', 'Nubank'], array_column($linhas, 0));
    }

    /** Escrito por extenso (e não lido de `ReportXlsx::header()`): se o código trocar colunas de lugar, o teste tem que perceber. */
    public function test_cabecalho_aba_larguras_painel_fixo_e_filtro_de_cada_tipo(): void
    {
        $esperado = [
            'debts' => ['aba' => 'Dívidas', 'ultima' => 'K', 'linhas' => 9, 'cabecalho' => ['Devedor', 'Competência', 'Tipo', 'Data da compra', 'Recebido em', 'Descrição', 'Origem', 'Categoria', 'Vencimento', 'Parcela', 'Valor']],
            'origin' => ['aba' => 'Por origem', 'ultima' => 'I', 'linhas' => 7, 'cabecalho' => ['Origem', 'Vencimento', 'Competência', 'Devedor', 'Data da compra', 'Descrição', 'Categoria', 'Parcela', 'Valor']],
            'category' => ['aba' => 'Por categoria', 'ultima' => 'H', 'linhas' => 7, 'cabecalho' => ['Categoria', 'Competência', 'Devedor', 'Data da compra', 'Descrição', 'Origem', 'Parcela', 'Valor']],
            'statement' => ['aba' => 'Extrato', 'ultima' => 'I', 'linhas' => 9, 'cabecalho' => ['Data', 'Tipo', 'Devedor', 'Competência', 'Descrição', 'Origem', 'Categoria', 'Parcela', 'Valor']],
            'balance' => ['aba' => 'Saldo geral', 'ultima' => 'E', 'linhas' => 4, 'cabecalho' => ['Devedor', 'Competência', 'Lançamentos', 'Recebimentos', 'Saldo']],
        ];

        foreach (ReportType::cases() as $tipo) {
            $e = $esperado[$tipo->value];
            $bytes = app(ReportXlsx::class)->xlsx($this->relatorio($tipo));
            $planilha = $this->parte($bytes, 'xl/worksheets/sheet1.xml');

            $this->assertSame($e['cabecalho'], ReportXlsx::header($tipo), "{$tipo->value}: cabeçalho");
            $this->assertSame($e['aba'], $tipo->sheetName(), "{$tipo->value}: nome da aba");
            $this->assertSame(count($e['cabecalho']), substr_count($planilha, '<col '), "{$tipo->value}: uma largura por coluna");
            $this->assertStringContainsString('<autoFilter ref="A1:'.$e['ultima'].($e['linhas'] + 1).'"', $planilha, "{$tipo->value}: filtro no cabeçalho e em todas as linhas");
            $this->assertMatchesRegularExpression('/<pane[^>]*ySplit="1"[^>]*state="frozen"|<pane[^>]*state="frozen"[^>]*ySplit="1"/', $planilha, "{$tipo->value}: a 1ª linha fica fixa");
            $this->assertStringContainsString('<b/>', $this->parte($bytes, 'xl/styles.xml'), "{$tipo->value}: cabeçalho em negrito");
        }
    }

    public function test_texto_que_viraria_formula_continua_texto_em_todos_os_tipos(): void
    {
        $hostil = Origin::factory()->create(['name' => '=cmd()', 'payday' => 1]);
        $categoria = Category::factory()->create(['name' => '@cat']);
        $this->mov($this->ana, $hostil, $categoria, '1.00', '2027-01', '2026-12-01', '+formula');

        foreach (ReportType::cases() as $tipo) {
            $bytes = app(ReportXlsx::class)->xlsx($this->relatorio($tipo));
            $planilha = $this->parte($bytes, 'xl/worksheets/sheet1.xml');

            $this->assertStringNotContainsString('<f>', $planilha, "{$tipo->value}: nenhuma célula é fórmula");
            $this->assertStringNotContainsString('<f ', $planilha, $tipo->value);

            if ($tipo !== ReportType::Balance) {
                $this->assertStringContainsString('t="inlineStr"><is><t>+formula</t>', $planilha, "{$tipo->value}: a descrição vai como texto");
            }
        }

        $this->assertSame('=cmd()', $this->planilha(ReportType::Origin)[0][0], 'o nome da origem, como foi digitado (sem apóstrofo)');
        $this->assertSame('@cat', $this->planilha(ReportType::Category)[0][0]);
    }

    /** O conteúdo de uma parte do zip do XLSX (`xl/worksheets/sheet1.xml`…). */
    private function parte(string $bytes, string $nome): string
    {
        $caminho = (string) tempnam(sys_get_temp_dir(), 'teste-xlsx-');
        file_put_contents($caminho, $bytes);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($caminho));
        $conteudo = (string) $zip->getFromName($nome);
        $zip->close();
        unlink($caminho);

        return $conteudo;
    }

    // ── o PDF de cada tipo ─────────────────────────────────────────────────────

    public function test_o_pdf_de_cada_tipo_e_um_pdf_de_verdade_com_o_titulo_certo(): void
    {
        foreach (ReportType::cases() as $tipo) {
            $r = $this->relatorio($tipo);
            $bytes = app(ReportPdf::class)->pdf($r);

            $this->assertStringStartsWith('%PDF-', $bytes, $tipo->value);
            $this->assertLessThan(200_000, strlen($bytes), $tipo->value);
            $this->assertStringContainsString('<title>'.$tipo->title().'</title>', app(ReportPdf::class)->html($r));
        }
    }

    public function test_pdf_por_origem_mostra_origem_vencimento_compras_e_o_total_da_fatura(): void
    {
        $html = $this->html(ReportType::Origin);

        foreach (['Origem: Itaú', 'Origem: Nubank', 'vence dia 10', 'vence dia 5', 'Origem: Sem origem', 'Fatura 01/2027', 'Fatura 02/2027', 'Total da fatura 01/2027 (2)', 'R$ 150,00', 'R$ 350,00', 'pão', 'Beto', 'Resumo por origem', 'Só lançamentos'] as $trecho) {
            $this->assertStringContainsString($trecho, $html, $trecho);
        }

        $this->assertStringContainsString('Origem: <strong>todas</strong>', $html);
        $this->assertStringNotContainsString('Recebimentos', $html, 'não há recebimentos neste relatório');
        $this->assertStringNotContainsString('pix da ana', $html);
    }

    public function test_pdf_por_categoria_mostra_a_origem_de_cada_compra_e_o_cabecalho_da_categoria(): void
    {
        $html = $this->html(ReportType::Category);

        foreach (['Categoria: Lazer', 'Categoria: Mercado', 'Categoria: Sem categoria', 'Resumo por categoria', 'Total 01/2027', 'R$ 220,00', 'Sem origem'] as $trecho) {
            $this->assertStringContainsString($trecho, $html, $trecho);
        }

        $this->assertStringContainsString('Categoria: <strong>todas</strong>', $html);
        $this->assertStringNotContainsString('vence dia', $html, 'categoria não tem vencimento');
    }

    public function test_pdf_com_filtro_de_origem_mostra_a_origem_no_cabecalho_e_sem_resumo_de_um_grupo_so(): void
    {
        $html = $this->html(ReportType::Origin, new ReportFilter(originId: $this->nubank->id));

        $this->assertStringContainsString('Origem: <strong>Nubank</strong>', $html);
        $this->assertStringNotContainsString('Resumo por origem', $html, 'um grupo só dispensa o resumo');
        $this->assertStringNotContainsString('Itaú', $html);
    }

    public function test_pdf_do_extrato_mostra_recebimentos_em_verde_com_sinal_e_os_totais(): void
    {
        $html = $this->html(ReportType::Statement);

        foreach (['Extrato Completo', 'pix da ana', 'Recebimento', '-R$ 50,00', 'Lançamentos (7)', 'Recebimentos (2)', 'R$ 600,00', 'R$ 80,00', 'R$ 520,00', 'Saldo do período', 'Sem origem', 'Devedor: <strong>todos</strong>'] as $trecho) {
            $this->assertStringContainsString($trecho, $html, $trecho);
        }

        $this->assertSame(2, preg_match_all('/<td class="r\s+rec\s*">-R\$ /', $html), 'os dois recebimentos em verde');
    }

    public function test_pdf_do_saldo_geral_tem_so_os_totais(): void
    {
        $html = $this->html(ReportType::Balance);

        foreach (['Saldo Geral', 'Saldo por devedor', 'Ana · por competência', 'Beto · por competência', 'R$ 520,00', 'R$ 330,00', 'R$ 190,00'] as $trecho) {
            $this->assertStringContainsString($trecho, $html, $trecho);
        }

        $this->assertStringNotContainsString('pão', $html, 'sem as linhas das compras');
        $this->assertStringNotContainsString('pix da ana', $html);
    }

    public function test_pdf_de_um_devedor_so_no_saldo_geral_nao_repete_o_resumo_por_devedor(): void
    {
        $html = $this->html(ReportType::Balance, new ReportFilter(memberId: $this->ana->id));

        $this->assertStringNotContainsString('Saldo por devedor', $html);
        $this->assertStringContainsString('Ana · por competência', $html);
        $this->assertStringContainsString('Devedor: <strong>Ana</strong>', $html);
    }

    public function test_pdf_agrupado_so_mostra_o_total_do_grupo_com_mais_de_uma_competencia(): void
    {
        $origem = $this->html(ReportType::Origin);

        $this->assertStringContainsString('Total de Nubank (3 compras)', $origem);
        $this->assertStringContainsString('Total de Itaú (3 compras)', $origem);
        $this->assertStringNotContainsString('Total de Sem origem', $origem, 'uma competência só: o total dela já é o do grupo');

        $categoria = $this->html(ReportType::Category);

        $this->assertStringContainsString('Total de Sem categoria (2 compras)', $categoria);
        $this->assertStringNotContainsString('Total de Lazer', $categoria);
        $this->assertStringNotContainsString('Total de Mercado', $categoria);
    }

    public function test_pdf_agrupado_rotula_a_coluna_que_nao_e_a_do_grupo(): void
    {
        $origem = $this->html(ReportType::Origin);
        $categoria = $this->html(ReportType::Category);

        $this->assertStringContainsString('<th style="width: 17%">Categoria</th>', $origem, 'agrupado por origem: a coluna é a categoria');
        $this->assertStringNotContainsString('<th style="width: 17%">Origem</th>', $origem);
        $this->assertStringContainsString('<th style="width: 17%">Origem</th>', $categoria, 'agrupado por categoria: a coluna é a origem');
        $this->assertStringNotContainsString('<th style="width: 17%">Categoria</th>', $categoria);
    }

    public function test_pdf_do_extrato_pinta_o_saldo_negativo_de_vermelho_e_o_positivo_nao(): void
    {
        $vermelho = '/Saldo do período<\/td>\s*<td class="r\s+neg\s*">/';

        $this->assertDoesNotMatchRegularExpression($vermelho, $this->html(ReportType::Statement), 'saldo de R$ 520,00: não é vermelho');

        $this->rec($this->ana, '1000.00', '2027-01', '2027-01-06', 'pagou a mais');

        $html = $this->html(ReportType::Statement);

        $this->assertMatchesRegularExpression($vermelho, $html);
        $this->assertStringContainsString('-R$ 480,00', $html);
    }

    public function test_pdf_do_saldo_geral_mostra_cada_competencia_pinta_o_negativo_e_avisa_do_arquivado(): void
    {
        $this->beto->forceFill(['archived_at' => now()])->save();
        // Ana paga a mais em 02/2027: R$ 200,00 de lançamentos e R$ 500,00 de recebimentos = saldo de -R$ 300,00.
        $this->rec($this->ana, '500.00', '2027-02', '2027-02-10', 'adiantamento');

        $html = $this->html(ReportType::Balance);

        $this->assertMatchesRegularExpression(
            '/<td>01\/2027<\/td>\s*<td class="r">R\$ 180,00<\/td>\s*<td class="r">R\$ 50,00<\/td>\s*<td class="r\s*">R\$ 130,00<\/td>/',
            $html,
            '01/2027 da Ana: 180 de lançamentos, 50 de recebimentos, saldo 130, sem vermelho',
        );
        $this->assertMatchesRegularExpression(
            '/<td>02\/2027<\/td>\s*<td class="r">R\$ 200,00<\/td>\s*<td class="r">R\$ 500,00<\/td>\s*<td class="r\s+neg\s*">-R\$ 300,00<\/td>/',
            $html,
            '02/2027 da Ana: pagou a mais, em vermelho',
        );
        $this->assertSame(2, substr_count($html, '(arquivado)'), 'o aviso sai na tabela de resumo e no título do devedor');
    }

    public function test_pdf_de_cada_tipo_vazio_diz_que_nao_achou_nada_e_ainda_gera_o_arquivo(): void
    {
        $filtro = new ReportFilter(from: Period::parse('2030-01'), to: Period::parse('2030-02'));

        foreach (ReportType::cases() as $tipo) {
            $r = $this->relatorio($tipo, $filtro);

            $this->assertTrue($r->isEmpty(), $tipo->value);
            $this->assertStringContainsString('Nenhum registro encontrado.', app(ReportPdf::class)->html($r));
            $this->assertStringStartsWith('%PDF-', app(ReportPdf::class)->pdf($r));
            $this->assertCount(0, $this->planilha($tipo, $filtro), 'a planilha vazia só tem o cabeçalho');
        }
    }

    public function test_texto_do_banco_e_escapado_em_todos_os_pdfs(): void
    {
        $perigosa = Origin::factory()->create(['name' => '<script>alert(1)</script>', 'payday' => 3]);
        $categoria = Category::factory()->create(['name' => '<img src="http://exemplo.invalid/x.png">']);
        $this->mov($this->ana, $perigosa, $categoria, '1.00', '2027-01', '2026-12-01', '<b>negrito</b>');

        foreach (ReportType::cases() as $tipo) {
            $html = $this->html($tipo);

            $this->assertStringNotContainsString('<script', $html, $tipo->value);
            $this->assertStringNotContainsString('<img', $html, $tipo->value);
            $this->assertStringNotContainsString('<b>negrito', $html, $tipo->value);
            $this->assertStringStartsWith('%PDF-', app(ReportPdf::class)->pdf($this->relatorio($tipo)));
        }
    }

    // ── nome do arquivo e legenda ──────────────────────────────────────────────

    public function test_nome_do_arquivo_de_cada_tipo(): void
    {
        $nome = fn (ReportType $t, ?ReportFilter $f = null): string => ReportFileName::for($this->relatorio($t, $f), 'pdf');

        $this->assertSame('relatorio-de-dividas.pdf', $nome(ReportType::Debts));
        $this->assertSame('relatorio-por-origem.pdf', $nome(ReportType::Origin));
        $this->assertSame('relatorio-por-categoria.pdf', $nome(ReportType::Category));
        $this->assertSame('extrato-completo.pdf', $nome(ReportType::Statement));
        $this->assertSame('saldo-geral.pdf', $nome(ReportType::Balance));

        $this->assertSame(
            'relatorio-por-origem-ana-nubank-2027-01-a-2027-12.pdf',
            $nome(ReportType::Origin, new ReportFilter($this->ana->id, Period::parse('2027-01'), Period::parse('2027-12'), originId: $this->nubank->id)),
        );
        $this->assertSame('relatorio-por-categoria-itau-mercado.pdf', $nome(ReportType::Category, new ReportFilter(originId: $this->itau->id, categoryId: $this->mercado->id)));
    }

    public function test_dois_tipos_do_mesmo_recorte_tem_nomes_diferentes(): void
    {
        $nomes = array_map(fn (ReportType $t): string => ReportFileName::for($this->relatorio($t), 'pdf'), ReportType::cases());

        $this->assertSame($nomes, array_values(array_unique($nomes)));
    }

    public function test_legenda_de_cada_tipo(): void
    {
        $legenda = fn (ReportType $t, ReportFormat $f = ReportFormat::Pdf, ?ReportFilter $filtro = null): string => ReportFiles::caption($this->relatorio($t, $filtro), $f);

        $this->assertSame('Relatório de Dívidas (PDF) · todos os devedores · todas as competências', $legenda(ReportType::Debts));
        $this->assertSame('Relatório por Origem (PDF) · todos os devedores · todas as origens · todas as competências', $legenda(ReportType::Origin));
        $this->assertSame('Relatório por Categoria (XLSX) · todos os devedores · todas as categorias · todas as competências', $legenda(ReportType::Category, ReportFormat::Xlsx));
        $this->assertSame('Extrato Completo (PDF) · todos os devedores · todas as competências', $legenda(ReportType::Statement));
        $this->assertSame('Saldo Geral (XLSX) · todos os devedores · todas as competências', $legenda(ReportType::Balance, ReportFormat::Xlsx));
        $this->assertSame(
            'Relatório por Origem (PDF) · Ana · Nubank · 01/2027',
            $legenda(ReportType::Origin, ReportFormat::Pdf, new ReportFilter($this->ana->id, Period::parse('2027-01'), Period::parse('2027-01'), originId: $this->nubank->id)),
        );
        $this->assertSame(
            'Relatório por Categoria (PDF) · todos os devedores · Itaú · Mercado · todas as competências',
            $legenda(ReportType::Category, ReportFormat::Pdf, new ReportFilter(originId: $this->itau->id, categoryId: $this->mercado->id)),
        );
    }

    public function test_o_escopo_do_cabecalho_so_mostra_origem_e_categoria_quando_o_tipo_ou_o_filtro_pedem(): void
    {
        $this->assertSame(['Devedor' => 'todos', 'Competências' => 'todas'], $this->relatorio(ReportType::Debts)->scope());
        $this->assertSame(['Devedor' => 'todos', 'Origem' => 'todas', 'Competências' => 'todas'], $this->relatorio(ReportType::Origin)->scope());
        $this->assertSame(['Devedor' => 'todos', 'Categoria' => 'todas', 'Competências' => 'todas'], $this->relatorio(ReportType::Category)->scope());
        $this->assertSame(
            ['Devedor' => 'Ana', 'Origem' => 'Nubank', 'Categoria' => 'Mercado', 'Competências' => '01/2027'],
            $this->relatorio(ReportType::Category, new ReportFilter($this->ana->id, Period::parse('2027-01'), Period::parse('2027-01'), $this->nubank->id, $this->mercado->id))->scope(),
        );
    }

    public function test_a_fabrica_gera_os_dois_formatos_de_cada_tipo(): void
    {
        foreach (ReportType::cases() as $tipo) {
            $r = $this->relatorio($tipo);

            $pdf = app(ReportFiles::class)->make($r, ReportFormat::Pdf);
            $xlsx = app(ReportFiles::class)->make($r, ReportFormat::Xlsx);

            $this->assertStringStartsWith('%PDF-', $pdf->contents, $tipo->value);
            $this->assertStringStartsWith('PK', $xlsx->contents, $tipo->value);
            $this->assertSame(str_replace('.xlsx', '.pdf', $xlsx->filename), $pdf->filename);
            $this->assertStringStartsWith($tipo->title(), $pdf->caption);
        }
    }
}
