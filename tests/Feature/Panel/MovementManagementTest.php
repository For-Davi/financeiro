<?php

namespace Tests\Feature\Panel;

use App\Domain\Actions\CreateMovements;
use App\Domain\Actions\NewMovements;
use App\Domain\Enums\AmountMode;
use App\Domain\Support\Money;
use App\Domain\Support\Period;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Panel\Concerns\LeErrosDaSessao;
use Tests\TestCase;

/**
 * F6-07: o administrador lança, edita (com escopo) e apaga lançamentos pelo painel, com os mesmos erros e alertas da
 * seção 7.1 do bot. (As rotas e o 403 do visualizador: `LedgerScreensTest`; recebimentos: `ReceiptManagementTest`; o
 * `/desfazer`: `LedgerUndoConflictTest`.) Nomes e valores fictícios; "hoje" é congelado em 2026-12-15.
 */
class MovementManagementTest extends TestCase
{
    use LeErrosDaSessao;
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

    /** O corpo que o formulário de "lançar" manda. */
    private function corpo(array $mudancas = []): array
    {
        return [
            'value' => '120,50',
            'mode' => 'per_installment',
            'quantity' => 1,
            'date_buy' => '2026-12-10',
            'period' => '2027-01',
            'member_id' => $this->devedor->id,
            'origin_id' => $this->origem->id,
            'category_id' => $this->categoria->id,
            'description' => 'Compra do mês',
            ...$mudancas,
        ];
    }

    /** O corpo que o formulário de "editar" manda: a parcela aberta, igualzinha (nada mudou), com o alcance. */
    private function corpoDe(Movement $parcela, array $mudancas = []): array
    {
        return [
            'value' => str_replace('.', ',', (string) $parcela->value),
            'date_buy' => $parcela->date_buy?->toDateString() ?? '',
            'period' => $parcela->period,
            'member_id' => $parcela->member_id,
            'origin_id' => $parcela->origin_id ?? 'none',
            'category_id' => $parcela->category_id ?? 'none',
            'description' => $parcela->description,
            'scope' => 'so_esta',
            ...$mudancas,
        ];
    }

    /**
     * Uma compra parcelada gravada pela própria ação do bot (sem histórico), com as parcelas na ordem.
     *
     * @return list<Movement>
     */
    private function compra(int $parcelas = 3, string $valor = '100', string $primeiroPeriodo = '2027-01'): array
    {
        app(CreateMovements::class)->handle(new NewMovements(
            Money::of($valor),
            AmountMode::PerInstallment,
            $parcelas,
            Period::parse($primeiroPeriodo),
            CarbonImmutable::parse('2026-12-10'),
            $this->devedor->id,
            $this->origem->id,
            $this->categoria->id,
            'Geladeira',
        ));

        return Movement::query()->orderBy('id')->get()->all();
    }

    /** @return list<array<string, mixed>> todas as linhas (inclusive as apagadas), sem as datas de controle */
    private function estado(): array
    {
        return Movement::withTrashed()->orderBy('id')->get()
            ->map(fn (Movement $m): array => [
                ...$m->only(['id', 'group_id', 'value', 'period', 'member_id', 'origin_id', 'category_id', 'description', 'installment']),
                'date_buy' => $m->date_buy?->toDateString(),
                'deleted_at' => $m->deleted_at?->toDateTimeString(),
            ])
            ->all();
    }

    private function gravar(string $metodo, string $uri, array $corpo = []): TestResponse
    {
        return $this->actingAs($this->admin)->from('/lancamentos')->call($metodo, $uri, $corpo);
    }

    private function lancar(array $mudancas = []): TestResponse
    {
        return $this->gravar('post', '/lancamentos', $this->corpo($mudancas));
    }

    private function editar(Movement $parcela, array $mudancas = []): TestResponse
    {
        return $this->gravar('put', "/lancamentos/{$parcela->id}", $this->corpoDe($parcela, $mudancas));
    }

    private function apagar(Movement $parcela, string $alcance): TestResponse
    {
        return $this->gravar('delete', "/lancamentos/{$parcela->id}", ['scope' => $alcance]);
    }

    private function assertNadaGravado(array $antes): void
    {
        $this->assertSame($antes, $this->estado());
        $this->assertSame(0, AuditLog::query()->count(), 'nada pode ter ido para o histórico');
    }

    // ------------------------------------------------------------------ lançar

    public function test_lanca_uma_compra_a_vista_e_avisa_na_tela(): void
    {
        $this->lancar()
            ->assertRedirect('/lancamentos')
            ->assertInertiaFlash('toast.type', 'success')
            ->assertInertiaFlash('toast.message', 'Lançamento gravado.');

        $linha = Movement::query()->sole();

        $this->assertSame('120.50', (string) $linha->value);
        $this->assertSame('2026-12-10', $linha->date_buy->toDateString());
        $this->assertSame('2027-01', $linha->period);
        $this->assertSame('1/1', $linha->installment);
        $this->assertTrue(Str::isUuid($linha->group_id));
        $this->assertSame([$this->devedor->id, $this->origem->id, $this->categoria->id], [$linha->member_id, $linha->origin_id, $linha->category_id]);
        $this->assertSame('Compra do mês', $linha->description);
    }

    public function test_lanca_parcelado_com_o_valor_por_parcela(): void
    {
        $this->lancar(['value' => '100', 'quantity' => 3])
            ->assertInertiaFlash('toast.message', '3 parcelas lançadas.');

        $linhas = Movement::query()->orderBy('id')->get();

        $this->assertSame(['1/3', '2/3', '3/3'], $linhas->pluck('installment')->all());
        $this->assertSame(['2027-01', '2027-02', '2027-03'], $linhas->pluck('period')->all());
        $this->assertSame(['100.00', '100.00', '100.00'], $linhas->pluck('value')->map(fn ($v) => (string) $v)->all());
        $this->assertCount(1, $linhas->pluck('group_id')->unique(), 'as parcelas são da mesma compra');
    }

    public function test_lanca_parcelado_pelo_total_e_a_ultima_parcela_absorve_a_diferenca(): void
    {
        $this->lancar(['value' => '100,00', 'mode' => 'total', 'quantity' => 3]);

        $this->assertSame(['33.33', '33.33', '33.34'], Movement::query()->orderBy('id')->get()->pluck('value')->map(fn ($v) => (string) $v)->all());
    }

    public function test_o_valor_aceita_o_jeito_de_escrever_do_bot(): void
    {
        $this->lancar(['value' => 'R$ 1.250,50']);
        $this->lancar(['value' => '10 reais', 'description' => 'outra']);

        $this->assertSame(['1250.50', '10.00'], Movement::query()->orderBy('id')->get()->pluck('value')->map(fn ($v) => (string) $v)->all());
    }

    public function test_origem_e_categoria_sao_opcionais_e_a_descricao_em_branco_vira_nula(): void
    {
        $this->lancar(['origin_id' => 'none', 'category_id' => 'none', 'description' => '   '])->assertRedirect('/lancamentos');

        $linha = Movement::query()->sole();

        $this->assertNull($linha->origin_id);
        $this->assertNull($linha->category_id);
        $this->assertNull($linha->description);
    }

    // ------------------------------------------------------------------ formato do pedido

    /** @return array<string, array{0: array<string, mixed>, 1: string}> o que muda no corpo e o campo que reclama */
    public static function pedidosInvalidos(): array
    {
        return [
            'valor ilegível' => [['value' => 'abc'], 'value'],
            'valor negativo' => [['value' => '-5'], 'value'],
            'valor com três casas' => [['value' => '10,555'], 'value'],
            'sem valor' => [['value' => ''], 'value'],
            'forma do valor desconhecida' => [['mode' => 'metade'], 'mode'],
            'quantidade ilegível' => [['quantity' => 'x'], 'quantity'],
            'sem quantidade' => [['quantity' => ''], 'quantity'],
            'data inexistente' => [['date_buy' => '2026-02-30'], 'date_buy'],
            'data em outro formato' => [['date_buy' => '10/12/2026'], 'date_buy'],
            'data muito antiga' => [['date_buy' => '1800-01-01'], 'date_buy'],
            'competência com mês 13' => [['period' => '2027-13'], 'period'],
            'competência sem hífen' => [['period' => '202701'], 'period'],
            'competência com mês de um dígito' => [['period' => '2027-1'], 'period'],
            'sem competência' => [['period' => ''], 'period'],
            'devedor que não existe' => [['member_id' => 99999], 'member_id'],
            'sem devedor' => [['member_id' => ''], 'member_id'],
            'origem que não existe' => [['origin_id' => 99999], 'origin_id'],
            'categoria que não existe' => [['category_id' => 99999], 'category_id'],
            'descrição enorme' => [['description' => 'x'], 'description'],
        ];
    }

    #[DataProvider('pedidosInvalidos')]
    public function test_pedido_mal_formado_e_recusado_e_nada_e_gravado(array $mudancas, string $campo): void
    {
        if ($campo === 'description') {
            $mudancas['description'] = str_repeat('x', 256);
        }

        $this->lancar($mudancas)->assertSessionHasErrors($campo);

        $this->assertSame(0, Movement::query()->count());
        $this->assertSame(0, AuditLog::query()->count());
    }

    /** O formulário manda o registro inteiro: um pedido sem o campo opcional não vale (e não apaga nada por engano). */
    public function test_pedido_sem_os_campos_opcionais_e_recusado(): void
    {
        foreach (['origin_id', 'category_id', 'description'] as $campo) {
            $corpo = $this->corpo();
            unset($corpo[$campo]);

            $this->gravar('post', '/lancamentos', $corpo)->assertSessionHasErrors($campo);
        }

        $this->assertSame(0, Movement::query()->count());
    }

    public function test_mensagens_de_formato_saem_em_portugues_com_o_nome_do_campo(): void
    {
        $this->lancar(['period' => '2027-13', 'date_buy' => '2026-02-30', 'member_id' => ''])->assertSessionHasErrors(['period', 'date_buy', 'member_id']);

        $erros = $this->errosDaSessao();

        $this->assertSame(['A competência precisa ser um mês no formato AAAA-MM, como 2027-01.'], $erros['period']);
        $this->assertStringContainsString('data da compra', $erros['date_buy'][0]);
        $this->assertStringContainsString('devedor', $erros['member_id'][0]);
    }

    // ------------------------------------------------------------------ erros da seção 7.1

    public function test_valor_zero_e_um_erro_com_a_mensagem_do_bot(): void
    {
        $this->lancar(['value' => '0'])->assertSessionHasErrors(['form' => 'O valor precisa ser de pelo menos R$ 0,01.']);

        $this->assertSame(0, Movement::query()->count());
    }

    public function test_total_pequeno_demais_para_as_parcelas_e_um_erro(): void
    {
        $this->lancar(['value' => '0,02', 'mode' => 'total', 'quantity' => 3])
            ->assertSessionHasErrors(['form' => 'R$ 0,02 em 3x deixaria menos de R$ 0,01 por parcela.']);
    }

    /** @return array<string, array{0: int}> */
    public static function quantidadesForaDoLimite(): array
    {
        return ['zero' => [0], 'negativa' => [-1], 'acima de mil' => [1001]];
    }

    #[DataProvider('quantidadesForaDoLimite')]
    public function test_quantidade_de_parcelas_fora_de_1_a_1000_e_um_erro(int $quantidade): void
    {
        $this->lancar(['quantity' => $quantidade])
            ->assertSessionHasErrors(['form' => "A quantidade de parcelas deve ficar entre 1 e 1000 (veio {$quantidade})."]);

        $this->assertSame(0, Movement::query()->count());
    }

    public function test_devedor_arquivado_e_um_erro(): void
    {
        $this->devedor->forceFill(['archived_at' => now()])->save();

        $this->lancar()->assertSessionHasErrors(['form' => 'Devedor «Beatriz» está arquivado.']);

        $this->assertSame(0, Movement::query()->count());
    }

    public function test_origem_e_categoria_arquivadas_sao_erros_e_vem_todos_de_uma_vez(): void
    {
        $this->origem->forceFill(['archived_at' => now()])->save();
        $this->categoria->forceFill(['archived_at' => now()])->save();

        $this->lancar()->assertSessionHasErrors(['form' => "Origem «Nubank» está arquivada.\nCategoria «Mercado» está arquivada."]);
    }

    // ------------------------------------------------------------------ alertas da seção 7.1

    private function assinatura(): string
    {
        return $this->errosDaSessao()['assinatura'][0];
    }

    public function test_alerta_nao_grava_e_volta_com_o_aviso_e_a_assinatura(): void
    {
        $this->lancar(['value' => '60.000,00'])
            ->assertRedirect('/lancamentos')
            ->assertSessionHasErrors(['alertas' => 'O valor informado (R$ 60.000,00) passa de R$ 50.000,00.', 'assinatura']);

        $this->assertSame(0, Movement::query()->count());
        $this->assertSame(0, AuditLog::query()->count());
    }

    public function test_com_a_assinatura_do_aviso_a_compra_e_gravada(): void
    {
        $this->lancar(['value' => '60.000,00']);
        $assinatura = $this->assinatura();

        $this->lancar(['value' => '60.000,00', 'confirm' => $assinatura])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast.message', 'Lançamento gravado.');

        $this->assertSame('60000.00', (string) Movement::query()->sole()->value);
        $this->assertSame(1, AuditLog::query()->count());
    }

    public function test_assinatura_de_outro_aviso_nao_serve(): void
    {
        $this->lancar(['value' => '60.000,00', 'confirm' => 'da-outra-compra'])
            ->assertSessionHasErrors(['alertas', 'assinatura']);

        $this->assertSame(0, Movement::query()->count());
    }

    /** Depois do aviso a pessoa mexeu num campo e isso gerou um alerta novo: ninguém viu o novo, então avisa de novo. */
    public function test_alerta_novo_depois_da_confirmacao_pede_confirmacao_de_novo(): void
    {
        $this->lancar(['value' => '60.000,00']);
        $assinatura = $this->assinatura();

        $this->lancar(['value' => '60.000,00', 'date_buy' => '2027-01-30', 'confirm' => $assinatura])
            ->assertSessionHasErrors(['alertas', 'assinatura']);

        $erros = $this->errosDaSessao();

        $this->assertStringContainsString('A data da compra (30/01/2027) está a mais de 7 dias à frente de hoje.', $erros['alertas'][0]);
        $this->assertStringContainsString('passa de R$ 50.000,00', $erros['alertas'][0]);
        $this->assertNotSame($assinatura, $erros['assinatura'][0]);
        $this->assertSame(0, Movement::query()->count());
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function alertas(): array
    {
        return [
            'data da compra muito à frente' => [['date_buy' => '2026-12-30'], 'A data da compra (30/12/2026) está a mais de 7 dias à frente de hoje.'],
            'competência antes do mês da compra' => [['period' => '2026-10'], 'O período (10/2026) é anterior ao mês da compra (12/2026).'],
            'competência a mais de 60 meses' => [['period' => '2032-02'], 'O período (02/2032) está a mais de 60 meses à frente.'],
            'mais de 60 parcelas' => [['quantity' => 61], 'São 61 parcelas (acima de 60): confira a quantidade.'],
        ];
    }

    #[DataProvider('alertas')]
    public function test_cada_alerta_da_secao_7_1_pede_confirmacao(array $mudancas, string $aviso): void
    {
        $this->lancar($mudancas)->assertSessionHasErrors(['alertas' => $aviso]);

        $this->assertSame(0, Movement::query()->count());

        $this->lancar([...$mudancas, 'confirm' => $this->assinatura()])->assertSessionHasNoErrors();

        $this->assertGreaterThan(0, Movement::query()->count());
    }

    public function test_possivel_duplicata_pede_confirmacao(): void
    {
        $this->lancar()->assertSessionHasNoErrors();

        $this->lancar()->assertSessionHasErrors(['alertas' => 'Parece repetido: já existe um lançamento com o mesmo devedor, valor, origem e data criado há menos de 10 minutos.']);

        $this->assertSame(1, Movement::query()->count());

        $this->travel(11)->minutes();

        $this->lancar()->assertSessionHasNoErrors();
        $this->assertSame(2, Movement::query()->count());
    }

    public function test_erro_ganha_do_alerta(): void
    {
        $this->lancar(['value' => '60.000,00', 'quantity' => 0])->assertSessionHasErrors('form')->assertSessionDoesntHaveErrors('alertas');
    }

    // ------------------------------------------------------------------ editar: o escopo

    public function test_edita_so_a_parcela_escolhida(): void
    {
        [$p1, $p2, $p3] = $this->compra();

        $this->editar($p2, ['value' => '150,00'])
            ->assertRedirect('/lancamentos')
            ->assertInertiaFlash('toast.type', 'success')
            ->assertInertiaFlash('toast.message', 'Lançamento alterado.');

        $this->assertSame(['100.00', '150.00', '100.00'], Movement::query()->orderBy('id')->get()->pluck('value')->map(fn ($v) => (string) $v)->all());
    }

    public function test_edita_a_parcela_e_as_seguintes(): void
    {
        [$p1, $p2, $p3] = $this->compra();

        $this->editar($p2, ['value' => '150,00', 'scope' => 'daqui'])->assertInertiaFlash('toast.message', '2 lançamentos alterados.');

        $this->assertSame(['100.00', '150.00', '150.00'], Movement::query()->orderBy('id')->get()->pluck('value')->map(fn ($v) => (string) $v)->all());
    }

    public function test_edita_a_compra_inteira(): void
    {
        $this->compra();

        $this->editar(Movement::query()->orderBy('id')->skip(1)->first(), ['value' => '150,00', 'scope' => 'grupo'])
            ->assertInertiaFlash('toast.message', '3 lançamentos alterados.');

        $this->assertSame(['150.00', '150.00', '150.00'], Movement::query()->orderBy('id')->get()->pluck('value')->map(fn ($v) => (string) $v)->all());
    }

    /**
     * Só o que a pessoa mudou vai para as parcelas atingidas: o formulário traz o valor e a data da parcela aberta, e
     * espalhá-los por todas apagaria o que cada uma tem (aqui, o centavo da última parcela).
     */
    public function test_so_o_que_mudou_e_espalhado_pelas_parcelas(): void
    {
        $this->lancar(['value' => '100,00', 'mode' => 'total', 'quantity' => 3]);
        $primeira = Movement::query()->orderBy('id')->first();

        $this->editar($primeira, ['description' => 'Nova descrição', 'scope' => 'grupo'])->assertInertiaFlash('toast.message', '3 lançamentos alterados.');

        $linhas = Movement::query()->orderBy('id')->get();

        $this->assertSame(['33.33', '33.33', '33.34'], $linhas->pluck('value')->map(fn ($v) => (string) $v)->all());
        $this->assertSame(['2027-01', '2027-02', '2027-03'], $linhas->pluck('period')->all());
        $this->assertSame(['Nova descrição'], $linhas->pluck('description')->unique()->all());
    }

    public function test_mudar_a_competencia_de_varias_parcelas_desloca_todas_pelo_mesmo_numero_de_meses(): void
    {
        [$p1, $p2, $p3] = $this->compra();

        $this->editar($p2, ['period' => '2027-04', 'scope' => 'grupo']);

        $this->assertSame(['2027-03', '2027-04', '2027-05'], Movement::query()->orderBy('id')->get()->pluck('period')->all());
    }

    public function test_mudar_a_competencia_das_seguintes_nao_mexe_na_anterior(): void
    {
        [$p1, $p2, $p3] = $this->compra();

        $this->editar($p2, ['period' => '2027-01', 'scope' => 'daqui']);

        $this->assertSame(['2027-01', '2027-01', '2027-02'], Movement::query()->orderBy('id')->get()->pluck('period')->all());
    }

    public function test_mudar_a_competencia_de_uma_parcela_vale_como_digitada(): void
    {
        [$p1, $p2, $p3] = $this->compra();

        $this->editar($p2, ['period' => '2027-09']);

        $this->assertSame(['2027-01', '2027-09', '2027-03'], Movement::query()->orderBy('id')->get()->pluck('period')->all());
    }

    public function test_troca_devedor_origem_e_categoria_e_tira_origem_e_categoria(): void
    {
        [$p1, $p2, $p3] = $this->compra();
        $outroDevedor = Member::factory()->create(['name' => 'Carlos']);
        $outraOrigem = Origin::factory()->create(['name' => 'Inter']);

        $this->editar($p1, ['member_id' => $outroDevedor->id, 'origin_id' => $outraOrigem->id, 'category_id' => 'none', 'scope' => 'grupo']);

        foreach (Movement::query()->get() as $linha) {
            $this->assertSame([$outroDevedor->id, $outraOrigem->id, null], [$linha->member_id, $linha->origin_id, $linha->category_id]);
        }

        $this->editar($p1->fresh(), ['origin_id' => 'none', 'description' => '']);

        $this->assertNull($p1->fresh()->origin_id);
        $this->assertNull($p1->fresh()->description, 'descrição em branco limpa o campo');
        $this->assertSame($outraOrigem->id, $p2->fresh()->origin_id, 'só a parcela escolhida');
    }

    public function test_muda_a_data_da_compra_de_todas(): void
    {
        $this->compra();

        $this->editar(Movement::query()->first(), ['date_buy' => '2026-12-12', 'scope' => 'grupo']);

        $this->assertSame(['2026-12-12'], Movement::query()->get()->map(fn (Movement $m) => $m->date_buy->toDateString())->unique()->values()->all());
    }

    public function test_salvar_sem_mudar_nada_avisa_e_nao_grava(): void
    {
        [$p1] = $this->compra();
        $antes = $this->estado();

        $this->editar($p1, ['scope' => 'grupo'])
            ->assertRedirect('/lancamentos')
            ->assertInertiaFlash('toast.type', 'info')
            ->assertInertiaFlash('toast.message', 'Nada mudou.');

        $this->assertNadaGravado($antes);
    }

    public function test_parcela_com_origem_arquivada_continua_editavel_em_outro_campo(): void
    {
        [$p1] = $this->compra(1);
        $this->origem->forceFill(['archived_at' => now()])->save();

        $this->editar($p1, ['description' => 'Corrigido'])->assertSessionHasNoErrors();

        $this->assertSame('Corrigido', $p1->fresh()->description);
        $this->assertSame($this->origem->id, $p1->fresh()->origin_id, 'a origem arquivada segue na parcela');
    }

    public function test_trocar_para_uma_origem_arquivada_e_um_erro(): void
    {
        [$p1] = $this->compra(1);
        $arquivada = Origin::factory()->create(['name' => 'Antiga', 'archived_at' => now()]);
        $antes = $this->estado();

        $this->editar($p1, ['origin_id' => $arquivada->id])->assertSessionHasErrors(['form' => 'Origem «Antiga» está arquivada.']);

        $this->assertNadaGravado($antes);
    }

    /** A coluna é `text`: um texto do legado maior que o limite do formulário não pode travar o registro. */
    public function test_descricao_antiga_longa_nao_impede_de_corrigir_outro_campo(): void
    {
        [$p1] = $this->compra(1);
        $longa = str_repeat('x', 300);
        $p1->update(['description' => $longa]);

        $this->editar($p1, ['value' => '150,00'])->assertSessionHasNoErrors();

        $this->assertSame('150.00', (string) $p1->fresh()->value);
        $this->assertSame($longa, $p1->fresh()->description);
    }

    /** O `textarea` devolve `\n` onde o banco tem `\r\n`: continua sendo o mesmo texto. */
    public function test_quebra_de_linha_do_navegador_nao_conta_como_mudanca_na_descricao(): void
    {
        [$p1] = $this->compra(1);
        $gravada = str_repeat('x', 300)."\r\nsegunda linha";
        $p1->update(['description' => $gravada]);
        $antes = $this->estado();

        $this->editar($p1, ['description' => str_replace("\r\n", "\n", $gravada)])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast.message', 'Nada mudou.');

        $this->assertNadaGravado($antes);
    }

    public function test_descricao_longa_alterada_volta_a_respeitar_o_limite(): void
    {
        [$p1] = $this->compra(1);
        $p1->update(['description' => str_repeat('x', 300)]);
        $antes = $this->estado();

        $this->editar($p1, ['description' => str_repeat('y', 300)])->assertSessionHasErrors('description');

        $this->assertNadaGravado($antes);
    }

    public function test_registro_sem_data_exige_a_data_em_vez_de_assumir_hoje(): void
    {
        [$p1] = $this->compra(1);
        $p1->update(['date_buy' => null]);
        $antes = $this->estado();

        $this->editar($p1, ['value' => '150,00'])->assertSessionHasErrors('date_buy');

        $this->assertNadaGravado($antes);
    }

    /** Parcelas já diferentes entre si (editadas uma a uma): mexer no valor de todas não iguala o resto. */
    public function test_editar_a_compra_inteira_nao_espalha_o_que_nao_foi_mudado(): void
    {
        [$p1, $p2] = $this->compra(2);
        $outro = Member::factory()->create(['name' => 'Carlos']);
        $p2->update(['date_buy' => '2026-11-05', 'member_id' => $outro->id, 'origin_id' => null, 'category_id' => null, 'description' => 'Só esta']);

        $this->editar($p1, ['value' => '150,00', 'scope' => 'grupo'])->assertSessionHasNoErrors();

        $p2->refresh();
        $this->assertSame('150.00', (string) $p2->value);
        $this->assertSame('2026-11-05', $p2->date_buy->toDateString());
        $this->assertSame($outro->id, (int) $p2->member_id);
        $this->assertNull($p2->origin_id);
        $this->assertNull($p2->category_id);
        $this->assertSame('Só esta', $p2->description);
    }

    public function test_competencia_antiga_fora_do_formato_so_se_corrige_na_propria_parcela(): void
    {
        [$p1] = $this->compra(2);
        $p1->update(['period' => '13/2026']);
        $antes = $this->estado();

        $this->editar($p1, ['period' => '2027-03', 'scope' => 'grupo'])
            ->assertSessionHasErrors(['form' => 'A competência dessa parcela não está num formato que dê para deslocar as outras junto; mexa só nela.']);
        $this->assertNadaGravado($antes);

        $this->editar($p1, ['period' => '2027-03'])->assertSessionHasNoErrors();
        $this->assertSame('2027-03', $p1->fresh()->period);
    }

    public function test_depois_de_gravar_volta_para_a_lista_como_ela_estava(): void
    {
        $lista = "/lancamentos?devedor={$this->devedor->id}&page=2";

        $this->actingAs($this->admin)->from($lista)->post('/lancamentos', $this->corpo())->assertRedirect($lista);
    }

    public function test_valor_zero_na_edicao_e_um_erro(): void
    {
        [$p1] = $this->compra(1);
        $antes = $this->estado();

        $this->editar($p1, ['value' => '0'])->assertSessionHasErrors(['form' => 'O valor precisa ser de pelo menos R$ 0,01.']);

        $this->assertNadaGravado($antes);
    }

    public function test_alerta_na_edicao_pede_confirmacao_e_com_ela_grava(): void
    {
        [$p1] = $this->compra(1);
        $antes = $this->estado();

        $this->editar($p1, ['value' => '60.000,00'])->assertSessionHasErrors(['alertas' => 'O valor informado (R$ 60.000,00) passa de R$ 50.000,00.']);
        $this->assertNadaGravado($antes);

        $this->editar($p1, ['value' => '60.000,00', 'confirm' => $this->assinatura()])->assertSessionHasNoErrors();

        $this->assertSame('60000.00', (string) $p1->fresh()->value);
    }

    /** O alerta olha só o que a edição toca: mexer na descrição de um lançamento que já era "estranho" não reacende nada. */
    public function test_editar_a_descricao_nao_reacende_alertas_do_que_ja_estava_gravado(): void
    {
        [$p1] = $this->compra(1, '60000');

        $this->editar($p1, ['description' => 'Só a descrição'])->assertSessionHasNoErrors();

        $this->assertSame('Só a descrição', $p1->fresh()->description);
    }

    public function test_alcance_nao_aceito_ou_ausente_e_recusado(): void
    {
        [$p1] = $this->compra(1);
        $antes = $this->estado();

        $this->editar($p1, ['scope' => 'todas'])->assertSessionHasErrors('scope');

        $corpo = $this->corpoDe($p1);
        unset($corpo['scope']);
        $this->gravar('put', "/lancamentos/{$p1->id}", $corpo)->assertSessionHasErrors('scope');

        $this->assertNadaGravado($antes);
    }

    public function test_lancamento_antigo_sem_grupo_so_pode_ser_mexido_sozinho(): void
    {
        $antigo = Movement::factory()->for($this->devedor)->create(['group_id' => null, 'installment' => null, 'value' => '10.00', 'period' => '2026-12']);
        $antes = $this->estado();

        $this->editar($antigo, ['value' => '20,00', 'scope' => 'grupo'])
            ->assertSessionHasErrors(['form' => 'Esse lançamento não tem as outras parcelas agrupadas; só dá para mexer nele sozinho.']);
        $this->editar($antigo, ['value' => '20,00', 'scope' => 'daqui'])->assertSessionHasErrors('form');
        $this->assertNadaGravado($antes);

        $this->editar($antigo, ['value' => '20,00'])->assertSessionHasNoErrors();
        $this->assertSame('20.00', (string) $antigo->fresh()->value);
    }

    public function test_parcela_sem_numero_nao_aceita_o_alcance_das_seguintes(): void
    {
        $esquisita = Movement::factory()->for($this->devedor)->create(['installment' => '', 'period' => '2026-12']);

        $this->editar($esquisita, ['description' => 'x', 'scope' => 'daqui'])
            ->assertSessionHasErrors(['form' => 'Esse lançamento não tem número de parcela; escolha só ele ou a compra inteira.']);
    }

    public function test_lancamento_apagado_ou_inexistente_da_404(): void
    {
        [$p1] = $this->compra(1);
        $p1->delete();

        $this->editar($p1)->assertNotFound();
        $this->apagar($p1, 'so_esta')->assertNotFound();
        $this->gravar('put', '/lancamentos/99999', $this->corpoDe($p1))->assertNotFound();
    }

    // ------------------------------------------------------------------ apagar

    public function test_apaga_so_a_parcela_escolhida(): void
    {
        [$p1, $p2, $p3] = $this->compra();

        $this->apagar($p2, 'so_esta')
            ->assertRedirect('/lancamentos')
            ->assertInertiaFlash('toast.type', 'success')
            ->assertInertiaFlash('toast.message', 'Lançamento apagado.');

        $this->assertSoftDeleted($p2);
        $this->assertNotSoftDeleted($p1);
        $this->assertNotSoftDeleted($p3);
    }

    public function test_apaga_a_parcela_e_as_seguintes(): void
    {
        [$p1, $p2, $p3] = $this->compra();

        $this->apagar($p2, 'daqui')->assertInertiaFlash('toast.message', '2 lançamentos apagados.');

        $this->assertNotSoftDeleted($p1);
        $this->assertSoftDeleted($p2);
        $this->assertSoftDeleted($p3);
    }

    public function test_apaga_a_compra_inteira_a_partir_de_qualquer_parcela(): void
    {
        [$p1, $p2, $p3] = $this->compra();
        $outra = Movement::factory()->for($this->devedor)->create();

        $this->apagar($p3, 'grupo')->assertInertiaFlash('toast.message', '3 lançamentos apagados.');

        foreach ([$p1, $p2, $p3] as $parcela) {
            $this->assertSoftDeleted($parcela);
        }

        $this->assertNotSoftDeleted($outra);
    }

    public function test_apagar_nao_remove_do_banco_e_a_linha_continua_la(): void
    {
        [$p1] = $this->compra(1);

        $this->apagar($p1, 'so_esta');

        $this->assertSame(1, Movement::withTrashed()->count());
        $this->assertSame(0, Movement::query()->count());
    }

    public function test_apagar_com_alcance_invalido_e_recusado(): void
    {
        [$p1] = $this->compra(1);
        $antes = $this->estado();

        $this->apagar($p1, 'tudo')->assertSessionHasErrors('scope');
        $this->gravar('delete', "/lancamentos/{$p1->id}")->assertSessionHasErrors('scope');

        $this->assertNadaGravado($antes);
    }

    public function test_apagar_as_seguintes_de_um_lancamento_sem_grupo_e_recusado(): void
    {
        $antigo = Movement::factory()->for($this->devedor)->create(['group_id' => null]);

        $this->apagar($antigo, 'grupo')->assertSessionHasErrors('form');

        $this->assertNotSoftDeleted($antigo);
    }

    // ------------------------------------------------------------------ histórico (auditoria do painel)

    public function test_lancar_deixa_uma_linha_do_painel_por_parcela(): void
    {
        $this->lancar(['value' => '100', 'quantity' => 3]);

        $linhas = AuditLog::query()->orderBy('id')->get();

        $this->assertCount(3, $linhas);
        $this->assertSame([$this->admin->id], $linhas->pluck('user_id')->unique()->all());
        $this->assertSame([null], $linhas->pluck('telegram_user_id')->unique()->all());
        $this->assertSame([null], $linhas->pluck('pending_action_id')->unique()->all(), 'sem pendência: o /desfazer do bot não alcança');
        $this->assertSame(['create'], $linhas->pluck('action')->unique()->all());
        $this->assertSame(Movement::query()->orderBy('id')->pluck('id')->all(), $linhas->pluck('subject_id')->all());
        $this->assertSame([Movement::query()->first()->group_id], $linhas->pluck('group_id')->unique()->all());
        $this->assertNull($linhas[0]->before);
        $this->assertSame('1/3', $linhas[0]->after['installment']);
    }

    public function test_editar_registra_o_antes_e_o_depois_so_das_linhas_que_mudaram(): void
    {
        [$p1, $p2, $p3] = $this->compra();
        // A 3ª já tem o valor pedido: não é regravada nem entra no histórico.
        $p3->update(['value' => '150.00']);

        $this->editar($p1, ['value' => '150,00', 'scope' => 'grupo']);

        $linhas = AuditLog::query()->orderBy('id')->get();

        $this->assertSame([$p1->id, $p2->id], $linhas->pluck('subject_id')->all());
        $this->assertSame('update', $linhas[0]->action);
        $this->assertSame('100.00', $linhas[0]->before['value']);
        $this->assertSame('150.00', $linhas[0]->after['value']);
        $this->assertSame([$this->admin->id], $linhas->pluck('user_id')->unique()->all());
    }

    public function test_apagar_registra_a_exclusao_com_a_data_no_depois(): void
    {
        [$p1, $p2] = $this->compra(2);

        $this->apagar($p1, 'grupo');

        $linhas = AuditLog::query()->orderBy('id')->get();

        $this->assertSame(['delete'], $linhas->pluck('action')->unique()->all());
        $this->assertSame([$p1->id, $p2->id], $linhas->pluck('subject_id')->all());
        $this->assertNull($linhas[0]->before['deleted_at']);
        $this->assertNotNull($linhas[0]->after['deleted_at']);
    }

    /** @return array<string, array{0: string}> */
    public static function gravacoes(): array
    {
        return ['lançar' => ['lancar'], 'editar' => ['editar'], 'apagar' => ['apagar']];
    }

    /** Ou a mudança e o registro ficam os dois, ou nenhum: nada muda sem deixar rastro. */
    #[DataProvider('gravacoes')]
    public function test_se_o_registro_falhar_a_mudanca_nao_fica(string $acao): void
    {
        [$p1, $p2] = $this->compra(2);
        $antes = $this->estado();

        DB::listen(function ($consulta): void {
            if (str_starts_with($consulta->sql, 'insert into `audit_logs`')) {
                throw new RuntimeException('o histórico falhou');
            }
        });

        $this->withoutExceptionHandling();

        try {
            match ($acao) {
                'lancar' => $this->lancar(['value' => '75', 'quantity' => 2]),
                'editar' => $this->editar($p1, ['value' => '150,00', 'scope' => 'grupo']),
                'apagar' => $this->apagar($p1, 'grupo'),
            };
            $this->fail('o erro do histórico devia subir');
        } catch (RuntimeException $e) {
            $this->assertSame('o histórico falhou', $e->getMessage());
        }

        $this->assertNadaGravado($antes);
    }

    public function test_recusa_nao_deixa_historico(): void
    {
        [$p1] = $this->compra(1);

        $this->lancar(['value' => '0'])->assertSessionHasErrors('form');
        $this->editar($p1, ['value' => '0'])->assertSessionHasErrors('form');

        $this->assertSame(0, AuditLog::query()->count());
    }

    // ------------------------------------------------------------------ log

    /** 🔒 O log registra só a ação e quantas linhas: nunca valor, devedor nem descrição. */
    public function test_o_log_traz_so_acao_linhas_e_autor(): void
    {
        Log::spy();

        $this->lancar(['value' => '987,65', 'quantity' => 2, 'description' => 'Segredo do Beltrano']);

        Log::shouldHaveReceived('info')
            ->withArgs(fn (string $mensagem, array $contexto = []): bool => $mensagem === 'painel.lancamento_gravado'
                && $contexto === ['acao' => 'create', 'linhas' => 2, 'por' => $this->admin->id]
                && ! str_contains((string) json_encode($contexto), 'Segredo'))
            ->once();
    }

    public function test_cada_acao_deixa_uma_linha_de_log(): void
    {
        [$p1] = $this->compra(2);

        Log::spy();

        $this->editar($p1, ['value' => '150,00', 'scope' => 'grupo']);
        $this->apagar($p1, 'grupo');

        foreach ([['update', 2], ['delete', 2]] as [$acao, $linhas]) {
            Log::shouldHaveReceived('info')
                ->withArgs(fn (string $mensagem, array $contexto = []): bool => $mensagem === 'painel.lancamento_gravado'
                    && $contexto === ['acao' => $acao, 'linhas' => $linhas, 'por' => $this->admin->id])
                ->once();
        }
    }

    public function test_recusa_e_nada_mudou_nao_deixam_log_de_gravacao(): void
    {
        [$p1] = $this->compra(1);

        Log::spy();

        $this->lancar(['value' => '0'])->assertSessionHasErrors('form');
        $this->lancar(['value' => '60.000,00'])->assertSessionHasErrors('alertas');
        $this->editar($p1)->assertSessionHasNoErrors();

        Log::shouldNotHaveReceived('info');
    }
}
