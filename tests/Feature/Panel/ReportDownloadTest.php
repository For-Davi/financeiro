<?php

namespace Tests\Feature\Panel;

use App\Domain\Enums\ReportType;
use App\Domain\Reports\ReportXlsx;
use App\Domain\Support\Money;
use App\Models\Category;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use App\Models\Receipt;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Testing\TestResponse;
use OpenSpout\Reader\XLSX\Reader;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * F6-09: baixar o que está filtrado no painel em PDF ou XLSX. O conteúdo dos relatórios é testado em `tests/Feature/Reports`;
 * aqui valem os filtros, o tipo, o nome do arquivo, as recusas e o mesmo total do painel. Nomes e valores fictícios;
 * "hoje" é congelado em 2026-12-15.
 */
class ReportDownloadTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Member $devedor;

    private Origin $origem;

    private Category $categoria;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00:00'));
        $this->withoutVite();

        $this->admin = User::factory()->admin()->create(['name' => 'Ana']);
        $this->devedor = Member::factory()->create(['name' => 'Beatriz']);
        $this->origem = Origin::factory()->create(['name' => 'Nubank']);
        $this->categoria = Category::factory()->create(['name' => 'Mercado']);
    }

    // ------------------------------------------------------------------ montagem

    private function lancamento(string $valor, string $competencia, array $atributos = []): Movement
    {
        return Movement::factory()->create([
            'member_id' => $this->devedor->id,
            'origin_id' => $this->origem->id,
            'category_id' => $this->categoria->id,
            'value' => $valor,
            'date_buy' => '2026-01-10',
            'period' => $competencia,
            'installment' => '1/1',
            'description' => null,
            ...$atributos,
        ]);
    }

    private function recebimento(string $valor, string $competencia, array $atributos = []): Receipt
    {
        return Receipt::factory()->create([
            'member_id' => $this->devedor->id,
            'value' => $valor,
            'date_receipt' => '2026-01-10',
            'period' => $competencia,
            'description' => null,
            ...$atributos,
        ]);
    }

    private function baixar(array $query, ?User $quem = null): TestResponse
    {
        return $this->actingAs($quem ?? $this->admin)->get('/relatorios?'.Arr::query($query));
    }

    /** @return list<list<mixed>> as linhas da planilha baixada; a primeira é o cabeçalho */
    private function planilha(array $query): array
    {
        $bytes = $this->baixar(['formato' => 'xlsx', ...$query])->assertOk()->streamedContent();
        $caminho = (string) tempnam(sys_get_temp_dir(), 'teste-xlsx-');
        file_put_contents($caminho, $bytes);

        $leitor = new Reader;
        $leitor->open($caminho);
        $linhas = [];

        foreach ($leitor->getSheetIterator() as $aba) {
            foreach ($aba->getRowIterator() as $linha) {
                $linhas[] = $linha->toArray();
            }
        }

        $leitor->close();
        unlink($caminho);

        return $linhas;
    }

    /** O valor é a última coluna nos relatórios com linhas. */
    private function valores(array $linhas): array
    {
        return array_map(static fn (array $linha): float => (float) end($linha), array_slice($linhas, 1));
    }

    private function props(array $filtros): array
    {
        return $this->actingAs($this->admin)->get('/dashboard?'.Arr::query($filtros))->assertOk()->viewData('page')['props'];
    }

    // ------------------------------------------------------------------ quem baixa

    public function test_os_dois_papeis_baixam_e_o_visitante_vai_para_o_login(): void
    {
        $this->get('/relatorios?formato=pdf')->assertRedirect('/login');
        $this->baixar(['formato' => 'xlsx'], User::factory()->viewer()->create())->assertOk();
        $this->baixar(['formato' => 'xlsx'])->assertOk();
    }

    public function test_conta_desativada_nao_baixa(): void
    {
        $desativada = User::factory()->admin()->create();
        $desativada->forceFill(['disabled_at' => now()])->save();

        $this->baixar(['formato' => 'xlsx'], $desativada)->assertRedirect('/login');
    }

    // ------------------------------------------------------------------ o arquivo

    /** @return iterable<string, array{string, string, string}> */
    public static function formatos(): iterable
    {
        yield 'pdf' => ['pdf', 'application/pdf', '%PDF'];
        yield 'xlsx' => ['xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'PK'];
    }

    #[DataProvider('formatos')]
    public function test_baixa_o_arquivo_com_o_nome_combinado_e_sem_cache(string $formato, string $mime, string $comeco): void
    {
        $this->lancamento('10.00', '2026-03');

        $resposta = $this->baixar(['formato' => $formato]);

        $resposta->assertOk()
            ->assertDownload("relatorio-de-dividas-2026-01-a-2026-12.{$formato}")
            ->assertHeader('Content-Type', $mime)
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', (string) $resposta->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $resposta->headers->get('Cache-Control'));
        $this->assertStringStartsWith($comeco, $resposta->streamedContent());
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function competencias(): iterable
    {
        yield 'sem nada: o ano corrente' => [[], '-2026-01-a-2026-12'];
        yield 'todos os anos' => [['ano' => 'all'], ''];
        yield 'ano e mês' => [['ano' => 2027, 'mes' => 1], '-2027-01'];
        yield 'só o começo' => [['de' => '2026-03'], '-a-partir-de-2026-03'];
        yield 'só o fim' => [['ate' => '2026-03'], '-ate-2026-03'];
        yield 'intervalo vence o ano' => [['ano' => 2027, 'de' => '2025-12', 'ate' => '2026-01'], '-2025-12-a-2026-01'];
    }

    #[DataProvider('competencias')]
    public function test_a_competencia_e_a_mesma_do_painel(array $filtros, string $sufixo): void
    {
        $this->baixar(['formato' => 'xlsx', ...$filtros])->assertOk()->assertDownload("relatorio-de-dividas{$sufixo}.xlsx");
    }

    public function test_o_devedor_filtrado_vale_para_os_dois_lados(): void
    {
        $outro = Member::factory()->create(['name' => 'Fulano']);
        $this->lancamento('1.00', '2025-12');
        $this->lancamento('2.00', '2026-03');
        $this->lancamento('4.00', '2026-03', ['member_id' => $outro->id]);
        $this->recebimento('0.50', '2026-03');
        $this->recebimento('0.25', '2027-01');

        $linhas = $this->planilha(['devedor' => $this->devedor->id]);

        $this->assertSame(['Lançamento', 'Recebimento'], array_column(array_slice($linhas, 1), 2));
        $this->assertSame([2.0, 0.5], $this->valores($linhas));
        $this->baixar(['formato' => 'xlsx', 'devedor' => $this->devedor->id])
            ->assertDownload('relatorio-de-dividas-beatriz-2026-01-a-2026-12.xlsx');
    }

    // ------------------------------------------------------------------ tipo

    /** @return iterable<string, array{list<string>, ReportType, string}> */
    public static function filtrosSoDeLancamento(): iterable
    {
        yield 'origem' => [['origem'], ReportType::Origin, 'relatorio-por-origem-nubank'];
        yield 'categoria' => [['categoria'], ReportType::Category, 'relatorio-por-categoria-mercado'];
        yield 'as duas' => [['origem', 'categoria'], ReportType::Origin, 'relatorio-por-origem-nubank-mercado'];
    }

    #[DataProvider('filtrosSoDeLancamento')]
    public function test_origem_ou_categoria_trocam_o_relatorio_e_tiram_os_recebimentos(array $campos, ReportType $tipo, string $nome): void
    {
        $this->lancamento('10.00', '2026-03');
        $this->lancamento('99.00', '2026-03', [
            'origin_id' => Origin::factory()->create()->id,
            'category_id' => Category::factory()->create()->id,
        ]);
        $this->recebimento('5.00', '2026-03');

        $filtros = Arr::only(['origem' => $this->origem->id, 'categoria' => $this->categoria->id], $campos);
        $linhas = $this->planilha($filtros);

        $this->assertSame(ReportXlsx::header($tipo), $linhas[0]);
        $this->assertSame([10.0], $this->valores($linhas));
        $this->baixar(['formato' => 'xlsx', ...$filtros])->assertDownload("{$nome}-2026-01-a-2026-12.xlsx");
    }

    /** @return iterable<string, array{string, string}> */
    public static function tipos(): iterable
    {
        yield 'dívidas' => ['debts', 'relatorio-de-dividas'];
        yield 'por origem' => ['origin', 'relatorio-por-origem'];
        yield 'por categoria' => ['category', 'relatorio-por-categoria'];
        yield 'extrato' => ['statement', 'extrato-completo'];
        yield 'saldo geral' => ['balance', 'saldo-geral'];
    }

    #[DataProvider('tipos')]
    public function test_o_tipo_escolhido_e_o_que_sai(string $tipo, string $nome): void
    {
        $this->lancamento('10.00', '2026-03');

        $this->assertSame(ReportXlsx::header(ReportType::from($tipo)), $this->planilha(['tipo' => $tipo])[0]);
        $this->baixar(['formato' => 'pdf', 'tipo' => $tipo])->assertDownload("{$nome}-2026-01-a-2026-12.pdf");
    }

    /** @return iterable<string, array{string, string}> */
    public static function tiposComRecebimento(): iterable
    {
        foreach (['origem', 'categoria'] as $filtro) {
            foreach (['debts', 'statement', 'balance'] as $tipo) {
                yield "{$tipo} com {$filtro}" => [$tipo, $filtro];
            }
        }
    }

    #[DataProvider('tiposComRecebimento')]
    public function test_tipo_com_recebimento_nao_aceita_origem_nem_categoria(string $tipo, string $filtro): void
    {
        $id = $filtro === 'origem' ? $this->origem->id : $this->categoria->id;

        $this->baixar(['formato' => 'pdf', 'tipo' => $tipo, $filtro => $id])->assertRedirect()->assertSessionHasErrors('tipo');
    }

    public function test_o_painel_oferece_os_tipos_que_o_filtro_aceita(): void
    {
        $tipos = fn (array $filtros): array => array_column($this->props($filtros)['report_types'], 'value');

        $this->assertSame(['debts', 'origin', 'category', 'statement', 'balance'], $tipos([]));
        $this->assertSame(['origin', 'category'], $tipos(['origem' => $this->origem->id]));
        $this->assertSame(['category', 'origin'], $tipos(['categoria' => $this->categoria->id]));
        $this->assertSame(['origin', 'category'], $tipos(['origem' => $this->origem->id, 'categoria' => $this->categoria->id]));
        $this->assertSame(['value' => 'debts', 'label' => 'Relatório de Dívidas', 'fits_pdf' => true], $this->props([])['report_types'][0]);
    }

    // ------------------------------------------------------------------ recusas

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function pedidosInvalidos(): iterable
    {
        yield 'sem formato' => [['formato' => null], 'formato'];
        yield 'formato que não existe' => [['formato' => 'csv'], 'formato'];
        yield 'tipo que não existe' => [['tipo' => 'tudo'], 'tipo'];
        yield 'devedor que não existe' => [['devedor' => 999999], 'devedor'];
        yield 'origem que não existe' => [['origem' => 999999], 'origem'];
        yield 'categoria que não existe' => [['categoria' => 999999], 'categoria'];
        yield 'intervalo invertido' => [['de' => '2026-02', 'ate' => '2026-01'], 'ate'];
        yield 'ano que não é número' => [['ano' => 'abc'], 'ano'];
    }

    #[DataProvider('pedidosInvalidos')]
    public function test_pedido_invalido_volta_com_erro_e_sem_arquivo(array $query, string $campo): void
    {
        $this->baixar(['formato' => 'pdf', ...$query])->assertRedirect()->assertSessionHasErrors($campo);
    }

    // ------------------------------------------------------------------ o limite do PDF

    private function tresLinhas(): void
    {
        $this->lancamento('1.00', '2026-03');
        $this->lancamento('2.00', '2026-03');
        $this->recebimento('1.00', '2026-03');
    }

    public function test_pdf_acima_do_limite_baixa_em_xlsx(): void
    {
        config(['financeiro.reports.max_rows' => 2]);
        $this->tresLinhas();

        $resposta = $this->baixar(['formato' => 'pdf']);

        $resposta->assertOk()
            ->assertDownload('relatorio-de-dividas-2026-01-a-2026-12.xlsx')
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertStringStartsWith('PK', $resposta->streamedContent());
    }

    public function test_pdf_no_limite_continua_pdf(): void
    {
        config(['financeiro.reports.max_rows' => 3]);
        $this->tresLinhas();

        $this->baixar(['formato' => 'pdf'])->assertOk()->assertDownload('relatorio-de-dividas-2026-01-a-2026-12.pdf');
    }

    public function test_o_xlsx_nao_tem_limite(): void
    {
        config(['financeiro.reports.max_rows' => 1]);
        $this->tresLinhas();

        $this->assertCount(4, $this->planilha([]), 'cabeçalho e as três linhas');
    }

    public function test_o_painel_diz_o_limite_e_quais_tipos_cabem_no_pdf(): void
    {
        config(['financeiro.reports.max_rows' => 2]);
        $this->tresLinhas();

        $props = $this->props([]);

        $this->assertSame(2, $props['pdf_max_rows']);
        $this->assertSame(
            ['debts' => false, 'origin' => true, 'category' => true, 'statement' => false, 'balance' => true],
            array_column($props['report_types'], 'fits_pdf', 'value'),
        );
    }

    // ------------------------------------------------------------------ o mesmo total do painel

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function recortes(): iterable
    {
        yield 'ano corrente' => [[]];
        yield 'tudo' => [['ano' => 'all']];
        yield 'um mês' => [['ano' => 2026, 'mes' => 3]];
        yield 'intervalo' => [['de' => '2025-12', 'ate' => '2026-03']];
        yield 'sem devedor fora do filtro de um' => [['ano' => 'all', 'devedor' => 'meu']];
    }

    #[DataProvider('recortes')]
    public function test_os_totais_do_arquivo_sao_os_do_painel(array $filtros): void
    {
        $this->lancamento('100.10', '2025-12');
        $this->lancamento('200.20', '2026-03');
        $this->lancamento('33.33', '2026-04', ['member_id' => Member::factory()->create()->id]);
        $this->lancamento('7.07', '2026-03', ['member_id' => null]);
        $this->lancamento('400.00', '2027-02', ['origin_id' => null]);
        $this->lancamento('999.00', '2026-03')->delete();
        $this->recebimento('50.05', '2025-12');
        $this->recebimento('1.01', '2026-05');
        $this->recebimento('888.00', '2026-03')->delete();

        if (($filtros['devedor'] ?? null) === 'meu') {
            $filtros['devedor'] = $this->devedor->id;
        }

        $somas = ['Lançamento' => 0.0, 'Recebimento' => 0.0];

        foreach (array_slice($this->planilha($filtros), 1) as $linha) {
            $somas[$linha[2]] += (float) end($linha);
        }

        $totais = $this->props($filtros)['totals'];
        $reais = static fn (float $soma): string => Money::of(number_format($soma, 2, '.', ''))->format();

        $this->assertSame($totais['launched_label'], $reais($somas['Lançamento']));
        $this->assertSame($totais['received_label'], $reais($somas['Recebimento']));
    }
}
