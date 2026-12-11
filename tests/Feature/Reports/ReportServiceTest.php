<?php

namespace Tests\Feature\Reports;

use App\Domain\Reports\DebtReport;
use App\Domain\Reports\ReportFilter;
use App\Domain\Reports\ReportTooLargeException;
use App\Domain\Services\ReportService;
use App\Domain\Support\Period;
use App\Models\Category;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use App\Models\Receipt;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Os dados do relatório de dívidas (F4-01): por devedor e competência, com lançamentos, recebimentos e saldo, e as
 * correções do PDF do legado (sem origem aparece, vencimento ordena como número). Banco `financeiro_test`, nomes fictícios.
 */
class ReportServiceTest extends TestCase
{
    use RefreshDatabase;

    private function membro(string $nome): Member
    {
        return Member::factory()->create(['name' => $nome]);
    }

    private function mov(?Member $membro, ?Origin $origem, string $valor, string $periodo, array $extra = []): Movement
    {
        return Movement::factory()->create($extra + [
            'member_id' => $membro?->id,
            'origin_id' => $origem?->id,
            'value' => $valor,
            'period' => $periodo,
            'date_buy' => '2026-12-02',
            'description' => null,
            'installment' => '1/1',
        ]);
    }

    private function rec(?Member $membro, string $valor, string $periodo, array $extra = []): Receipt
    {
        return Receipt::factory()->create($extra + [
            'member_id' => $membro?->id,
            'value' => $valor,
            'period' => $periodo,
            'date_receipt' => '2026-12-20',
            'description' => null,
        ]);
    }

    private function relatorio(?ReportFilter $filtro = null): DebtReport
    {
        return app(ReportService::class)->debts($filtro ?? new ReportFilter);
    }

    public function test_sem_nenhum_dado_o_relatorio_fica_vazio(): void
    {
        $r = $this->relatorio();

        $this->assertTrue($r->isEmpty());
        $this->assertSame([], $r->members);
        $this->assertSame('0.00', $r->totals->balance()->amount());
    }

    public function test_agrupa_por_devedor_pelo_nome_sem_acento_nem_caixa_e_o_sem_devedor_vai_por_ultimo(): void
    {
        $zeca = $this->membro('Zeca');
        $ana = $this->membro('Ângela');
        $beto = $this->membro('beto');
        $origem = Origin::factory()->create();

        foreach ([$zeca, $ana, $beto, null] as $quem) {
            $this->mov($quem, $origem, '10.00', '2027-01');
        }

        $this->assertSame(['Ângela', 'beto', 'Zeca', 'Sem devedor'], array_map(fn ($m) => $m->name, $this->relatorio()->members));
        $this->assertNull($this->relatorio()->members[3]->memberId);
    }

    public function test_as_competencias_vem_em_ordem_e_incluem_a_que_so_tem_recebimento_ou_so_lancamento(): void
    {
        $fulano = $this->membro('Fulano');
        $origem = Origin::factory()->create();

        $this->mov($fulano, $origem, '100.00', '2027-02');
        $this->mov($fulano, $origem, '50.00', '2026-12');
        $this->rec($fulano, '70.00', '2027-03');

        $periodos = $this->relatorio()->members[0]->periods;

        $this->assertSame(['2026-12', '2027-02', '2027-03'], array_map(fn ($p) => $p->period->value(), $periodos));
        $this->assertSame([1, 1, 0], array_map(fn ($p) => $p->totals->movementCount, $periodos));
        $this->assertSame([0, 0, 1], array_map(fn ($p) => $p->totals->receiptCount, $periodos));
    }

    public function test_o_saldo_e_lancamentos_menos_recebimentos_em_cada_nivel_e_pode_ficar_negativo(): void
    {
        $fulano = $this->membro('Fulano');
        $beatriz = $this->membro('Beatriz');
        $origem = Origin::factory()->create();

        $this->mov($fulano, $origem, '100.00', '2027-01');
        $this->mov($fulano, $origem, '40.50', '2027-01');
        $this->rec($fulano, '30.00', '2027-01');
        $this->rec($fulano, '200.00', '2027-02'); // pagou adiantado: saldo negativo nessa competência
        $this->mov($beatriz, $origem, '10.00', '2027-01');

        $r = $this->relatorio();
        [$b, $f] = $r->members;

        $this->assertSame('Beatriz', $b->name);
        $this->assertSame('10.00', $b->totals->balance()->amount());

        $this->assertSame(['110.50', '-200.00'], array_map(fn ($p) => $p->totals->balance()->amount(), $f->periods));
        $this->assertSame('140.50', $f->totals->movements->amount());
        $this->assertSame('230.00', $f->totals->receipts->amount());
        $this->assertSame('-89.50', $f->totals->balance()->amount());

        $this->assertSame('150.50', $r->totals->movements->amount());
        $this->assertSame('-79.50', $r->totals->balance()->amount(), 'o total do relatório é a soma dos devedores');
    }

    public function test_a_soma_e_exata_sem_float(): void
    {
        $fulano = $this->membro('Fulano');
        $origem = Origin::factory()->create();

        $this->mov($fulano, $origem, '0.10', '2027-01');
        $this->mov($fulano, $origem, '0.20', '2027-01');
        $this->mov($fulano, $origem, '33.33', '2027-01');
        $this->mov($fulano, $origem, '33.33', '2027-01');
        $this->mov($fulano, $origem, '33.34', '2027-01');

        $this->assertSame('100.30', $this->relatorio()->totals->movements->amount());
    }

    public function test_o_vencimento_ordena_como_numero_e_depois_vem_sem_vencimento_e_sem_origem(): void
    {
        $fulano = $this->membro('Fulano');
        // Os nomes seguem a ordem CONTRÁRIA do vencimento: se a ordenação olhasse o nome, o teste pegaria.
        $dez = Origin::factory()->create(['name' => 'Beta', 'payday' => 10]);
        $cinco = Origin::factory()->create(['name' => 'Zeta', 'payday' => 5]);
        $vinteOito = Origin::factory()->create(['name' => 'Alfa', 'payday' => 28]);
        $lote = Origin::factory()->batch()->create(['name' => 'Aaa Lote']);

        $this->mov($fulano, null, '1.00', '2027-01', ['description' => 'sem origem']);
        $this->mov($fulano, $lote, '2.00', '2027-01', ['description' => 'lote']);
        $this->mov($fulano, $vinteOito, '3.00', '2027-01', ['description' => 'vinte e oito']);
        $this->mov($fulano, $dez, '4.00', '2027-01', ['description' => 'dez']);
        $this->mov($fulano, $cinco, '5.00', '2027-01', ['description' => 'cinco']);

        $linhas = $this->relatorio()->members[0]->periods[0]->movements;

        $this->assertSame(['cinco', 'dez', 'vinte e oito', 'lote', 'sem origem'], array_map(fn ($l) => $l->description, $linhas), '"10" não pode vir antes de "5" (o legado ordenava como texto)');
        $this->assertSame([5, 10, 28, null, null], array_map(fn ($l) => $l->originPayday, $linhas));
    }

    public function test_na_mesma_origem_ordena_pela_data_da_compra_e_depois_pelo_id(): void
    {
        $fulano = $this->membro('Fulano');
        $origem = Origin::factory()->create(['payday' => 5]);

        $c = $this->mov($fulano, $origem, '1.00', '2027-01', ['date_buy' => '2026-12-20', 'description' => 'c']);
        $a = $this->mov($fulano, $origem, '1.00', '2027-01', ['date_buy' => '2026-11-02', 'description' => 'a']);
        $b1 = $this->mov($fulano, $origem, '1.00', '2027-01', ['date_buy' => '2026-12-01', 'description' => 'b1']);
        $b2 = $this->mov($fulano, $origem, '1.00', '2027-01', ['date_buy' => '2026-12-01', 'description' => 'b2']);

        $linhas = $this->relatorio()->members[0]->periods[0]->movements;

        $this->assertSame(['a', 'b1', 'b2', 'c'], array_map(fn ($l) => $l->description, $linhas));
        $this->assertSame([$a->id, $b1->id, $b2->id, $c->id], array_map(fn ($l) => $l->id, $linhas));
    }

    public function test_lancamento_sem_origem_aparece_na_lista_e_a_soma_das_linhas_fecha_com_o_total(): void
    {
        $fulano = $this->membro('Fulano');
        $origem = Origin::factory()->create();

        $this->mov($fulano, $origem, '100.00', '2027-01');
        $this->mov($fulano, null, '30.50', '2027-01', ['description' => 'órfão']);

        $periodo = $this->relatorio()->members[0]->periods[0];

        $this->assertCount(2, $periodo->movements, 'o PDF do legado somava o sem origem mas não o listava');
        $orfao = $periodo->movements[1];
        $this->assertNull($orfao->originName);
        $this->assertSame('órfão', $orfao->description);

        $soma = array_reduce($periodo->movements, fn (string $c, $l) => bcadd($c, $l->value->amount(), 2), '0.00');
        $this->assertSame($soma, $periodo->totals->movements->amount());
        $this->assertSame('130.50', $soma);
    }

    public function test_as_linhas_trazem_descricao_parcela_categoria_origem_e_datas(): void
    {
        $fulano = $this->membro('Fulano');
        $origem = Origin::factory()->create(['name' => 'Itaú', 'payday' => 5]);
        $categoria = Category::factory()->create(['name' => 'Lazer']);

        $this->mov($fulano, $origem, '150.00', '2027-01', ['category_id' => $categoria->id, 'description' => 'Tênis', 'installment' => '4/6', 'date_buy' => '2026-10-05']);
        $this->rec($fulano, '150.00', '2027-01', ['description' => 'Pix', 'date_receipt' => '2026-12-20']);

        $periodo = $this->relatorio()->members[0]->periods[0];
        $linha = $periodo->movements[0];

        $this->assertSame(['Tênis', '4/6', 'Lazer', 'Itaú', 5, '150.00', '05/10/2026'], [
            $linha->description, $linha->installment, $linha->categoryName, $linha->originName, $linha->originPayday, $linha->value->amount(), $linha->dateBuy?->format('d/m/Y'),
        ]);
        $this->assertSame(['Pix', '150.00', '20/12/2026'], [$periodo->receipts[0]->description, $periodo->receipts[0]->value->amount(), $periodo->receipts[0]->dateReceipt?->format('d/m/Y')]);
    }

    public function test_recebimentos_saem_pela_data_do_recebimento(): void
    {
        $fulano = $this->membro('Fulano');

        $this->rec($fulano, '3.00', '2027-01', ['date_receipt' => '2026-12-22', 'description' => 'terceiro']);
        $this->rec($fulano, '1.00', '2027-01', ['date_receipt' => '2026-12-01', 'description' => 'primeiro']);
        $this->rec($fulano, '2.00', '2027-01', ['date_receipt' => '2026-12-10', 'description' => 'segundo']);

        $this->assertSame(['primeiro', 'segundo', 'terceiro'], array_map(fn ($l) => $l->description, $this->relatorio()->members[0]->periods[0]->receipts));
    }

    public function test_linhas_apagadas_nao_entram(): void
    {
        $fulano = $this->membro('Fulano');
        $origem = Origin::factory()->create();

        $this->mov($fulano, $origem, '10.00', '2027-01');
        Movement::factory()->deleted()->create(['member_id' => $fulano->id, 'origin_id' => $origem->id, 'value' => '999.00', 'period' => '2027-01']);
        $this->rec($fulano, '4.00', '2027-01');
        Receipt::factory()->deleted()->create(['member_id' => $fulano->id, 'value' => '888.00', 'period' => '2027-01']);

        $r = $this->relatorio();

        $this->assertSame('10.00', $r->totals->movements->amount());
        $this->assertSame('4.00', $r->totals->receipts->amount());
        $this->assertSame(1, $r->totals->movementCount);
        $this->assertSame(1, $r->totals->receiptCount);
    }

    public function test_devedor_e_origem_arquivados_continuam_no_relatorio_com_a_marca(): void
    {
        $arquivado = Member::factory()->archived()->create(['name' => 'Antigo']);
        $ativo = $this->membro('Atual');
        $origem = Origin::factory()->archived()->create(['name' => 'Cartão Velho', 'payday' => 3]);

        $this->mov($arquivado, $origem, '10.00', '2027-01');
        $this->mov($ativo, $origem, '10.00', '2027-01');

        $r = $this->relatorio();

        $this->assertSame([['Antigo', true], ['Atual', false]], array_map(fn ($m) => [$m->name, $m->archived], $r->members));
        $this->assertSame('Cartão Velho', $r->members[0]->periods[0]->movements[0]->originName);
    }

    public function test_filtra_por_devedor_e_devolve_o_nome(): void
    {
        $fulano = $this->membro('Fulano');
        $beatriz = $this->membro('Beatriz');
        $origem = Origin::factory()->create();

        $this->mov($fulano, $origem, '10.00', '2027-01');
        $this->mov($beatriz, $origem, '20.00', '2027-01');
        $this->rec($beatriz, '5.00', '2027-01');

        $r = $this->relatorio(new ReportFilter($beatriz->id));

        $this->assertSame('Beatriz', $r->memberName);
        $this->assertSame(['Beatriz'], array_map(fn ($m) => $m->name, $r->members));
        $this->assertSame('15.00', $r->totals->balance()->amount());
    }

    public function test_devedor_sem_nada_no_recorte_da_relatorio_vazio_com_o_nome(): void
    {
        $fulano = $this->membro('Fulano');
        $this->mov($fulano, Origin::factory()->create(), '10.00', '2027-01');
        $vazio = $this->membro('Vazio');

        $r = $this->relatorio(new ReportFilter($vazio->id));

        $this->assertTrue($r->isEmpty());
        $this->assertSame('Vazio', $r->memberName);
    }

    public function test_devedor_que_nao_existe_e_erro(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Devedor não encontrado.');

        $this->relatorio(new ReportFilter(999999));
    }

    public function test_filtra_pela_competencia_inclusive_nas_duas_pontas_e_nao_pela_data_da_compra(): void
    {
        $fulano = $this->membro('Fulano');
        $origem = Origin::factory()->create();

        foreach (['2026-12', '2027-01', '2027-02', '2027-03', '2027-04'] as $periodo) {
            // a data da compra fica sempre fora do intervalo: só a competência decide
            $this->mov($fulano, $origem, '10.00', $periodo, ['date_buy' => '2020-01-01']);
            $this->rec($fulano, '1.00', $periodo);
        }

        $periodos = fn (ReportFilter $f): array => array_map(fn ($p) => $p->period->value(), $this->relatorio($f)->members[0]->periods);

        $this->assertSame(['2027-01', '2027-02', '2027-03'], $periodos(new ReportFilter(null, Period::parse('2027-01'), Period::parse('2027-03'))));
        $this->assertSame(['2027-02'], $periodos(new ReportFilter(null, Period::parse('2027-02'), Period::parse('2027-02'))));
        $this->assertSame(['2027-03', '2027-04'], $periodos(new ReportFilter(null, Period::parse('2027-03'))));
        $this->assertSame(['2026-12', '2027-01'], $periodos(new ReportFilter(null, null, Period::parse('2027-01'))));
        $this->assertCount(5, $periodos(new ReportFilter));
    }

    public function test_competencia_inicial_depois_da_final_e_erro(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->relatorio(new ReportFilter(null, Period::parse('2027-03'), Period::parse('2027-01')));
    }

    public function test_o_texto_do_intervalo_de_competencias(): void
    {
        $r = fn (?string $de, ?string $ate): string => $this->relatorio(new ReportFilter(null, $de ? Period::parse($de) : null, $ate ? Period::parse($ate) : null))->periodLabel();

        $this->assertSame('01/2027 a 12/2027', $r('2027-01', '2027-12'));
        $this->assertSame('03/2027', $r('2027-03', '2027-03'));
        $this->assertSame('a partir de 01/2027', $r('2027-01', null));
        $this->assertSame('até 12/2027', $r(null, '2027-12'));
        $this->assertSame('todas', $r(null, null));
    }

    public function test_recusa_o_que_passa_do_teto_de_linhas_somando_lancamentos_e_recebimentos(): void
    {
        config(['financeiro.reports.max_rows' => 5]);
        $fulano = $this->membro('Fulano');
        $origem = Origin::factory()->create();

        foreach (range(1, 3) as $i) {
            $this->mov($fulano, $origem, '1.00', '2027-01');
        }
        $this->rec($fulano, '1.00', '2027-01');
        $this->rec($fulano, '1.00', '2027-01');

        $this->assertFalse($this->relatorio()->isEmpty(), 'exatamente no teto ainda passa');

        $this->rec($fulano, '1.00', '2027-01');

        try {
            $this->relatorio();
            $this->fail('devia recusar');
        } catch (ReportTooLargeException $e) {
            $this->assertStringContainsString('6 linhas', $e->getMessage());
            $this->assertStringContainsString('o máximo é 5', $e->getMessage());
            $this->assertStringContainsString('Filtre por um devedor', $e->getMessage());
        }

        $this->assertNotNull($this->relatorio(new ReportFilter(null, Period::parse('2030-01'), Period::parse('2030-02'))), 'um recorte menor passa');
    }

    public function test_a_hora_do_relatorio_e_a_de_agora_ou_a_informada(): void
    {
        $agora = CarbonImmutable::parse('2026-12-11 14:30:00');
        CarbonImmutable::setTestNow($agora);

        try {
            $this->assertSame('2026-12-11 14:30:00', $this->relatorio()->generatedAt->format('Y-m-d H:i:s'));
        } finally {
            CarbonImmutable::setTestNow();
        }

        $informada = CarbonImmutable::parse('2030-01-02 03:04:05');
        $this->assertTrue($informada->equalTo(app(ReportService::class)->debts(new ReportFilter, $informada)->generatedAt));
    }

    public function test_o_numero_de_consultas_nao_cresce_com_o_numero_de_linhas(): void
    {
        $fulano = $this->membro('Fulano');
        $contar = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->relatorio();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };

        $this->mov($fulano, Origin::factory()->create(), '1.00', '2027-01', ['category_id' => Category::factory()->create()->id]);
        $poucas = $contar();

        foreach (range(1, 20) as $i) {
            $this->mov($this->membro("Devedor $i"), Origin::factory()->create(), '1.00', '2027-0'.(1 + $i % 9), ['category_id' => Category::factory()->create()->id]);
        }

        $this->assertSame($poucas, $contar(), 'sem N+1: origem e categoria vêm em consultas só');
    }

    public function test_so_le_nao_grava_nada(): void
    {
        $fulano = $this->membro('Fulano');
        $this->mov($fulano, Origin::factory()->create(), '10.00', '2027-01');
        $antes = [Movement::query()->count(), Receipt::query()->count(), Member::query()->count(), Movement::query()->max('updated_at')];

        $this->relatorio();

        $this->assertSame($antes, [Movement::query()->count(), Receipt::query()->count(), Member::query()->count(), Movement::query()->max('updated_at')]);
    }
}
