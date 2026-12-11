<?php

namespace Tests\Feature\Ai\Tools;

use App\Ai\Tools\ProposeMovementsTool;
use App\Domain\Enums\PendingStatus;
use App\Domain\Enums\PendingType;
use App\Models\Category;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ai\Tools\Concerns\CallsWriteTools;
use Tests\TestCase;

/**
 * `propose_movements` (F3-04): os exemplos da seção 8.4 viram propostas, e o que está errado **não** vira. A tool
 * nunca grava lançamentos: só cria a pendência. Hoje = 10/12/2026. Só nomes fictícios.
 */
class ProposeMovementsToolTest extends TestCase
{
    use CallsWriteTools;
    use RefreshDatabase;

    private Member $beatriz;

    private Origin $nubank;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararEscrita();

        $this->beatriz = Member::factory()->create(['name' => 'Beatriz', 'aliases' => ['Bia']]);
        $this->nubank = Origin::factory()->create(['name' => 'Nubank']);
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function lancar(array $item): array
    {
        return $this->chamarEscrita(ProposeMovementsTool::class, ['items' => [$item]]);
    }

    /** @return array<string, mixed> */
    private function compraDoExemplo(): array
    {
        return ['value' => '10', 'first_period' => '2027-01', 'date_buy' => '10/12/2026', 'member' => 'Beatriz', 'origin' => 'Nubank'];
    }

    public function test_a_frase_do_exemplo_vira_uma_proposta_de_uma_linha(): void
    {
        // "lance 10 reais para beatriz no nubank, pagar em janeiro de 2027, compra em 10/12/2026"
        $r = $this->lancar($this->compraDoExemplo());

        $pendencia = $this->pendenciaDe($r);

        $this->assertTrue($r['criada']);
        $this->assertSame('lançar compras', $r['tipo']);
        $this->assertSame([[
            'devedor' => 'Beatriz', 'origem' => 'Nubank', 'parcelas' => 1, 'valor_da_parcela' => 'R$ 10,00', 'total' => 'R$ 10,00',
            'primeira_competencia' => '01/2027', 'data_da_compra' => '10/12/2026',
        ]], $r['resumo']['compras']);
        $this->assertArrayNotHasKey('alertas', $r);
        $this->assertArrayNotHasKey('avisos_do_sistema', $r);

        $this->assertSame(PendingType::CreateMovements, $pendencia->type);
        $this->assertSame(PendingStatus::Pending, $pendencia->status);
        $this->assertSame((int) $this->autor->getKey(), (int) $pendencia->telegram_user_id);
        $this->assertEquals([
            'amount' => '10.00', 'mode' => 'per_installment', 'quantity' => 1, 'first_period' => '2027-01', 'date_buy' => '2026-12-10',
            'member_id' => $this->beatriz->id, 'origin_id' => $this->nubank->id, 'category_id' => null, 'description' => null,
        ], $pendencia->payload['purchases'][0]);
    }

    public function test_a_tool_nunca_grava_lancamentos(): void
    {
        $this->pendenciaDe($this->lancar($this->compraDoExemplo()));

        $this->assertSame(0, $this->totalDeLancamentos());
        $this->assertSame(0, $this->totalDeAuditorias());
        $this->assertSame(1, $this->totalDePendencias());
    }

    public function test_a_orientacao_lembra_que_ainda_nao_foi_gravado(): void
    {
        $r = $this->lancar($this->compraDoExemplo());

        $this->assertStringContainsString('AINDA NÃO foi gravada', $r['orientacao']);
        $this->assertStringContainsString('Não repita a tabela', $r['orientacao']);
    }

    // ── parcelas e valor por parcela × total ───────────────────────────────────

    public function test_300_em_3x_total_vira_tres_parcelas_de_100(): void
    {
        // "300 em 3x pro fulano no itaú a partir de fevereiro"
        $r = $this->lancar(['value' => '300', 'value_mode' => 'total', 'quantity' => 3, 'first_period' => '2027-02', 'member' => 'Beatriz', 'origin' => 'Nubank']);

        $this->pendenciaDe($r);

        $compra = $r['resumo']['compras'][0];

        $this->assertSame(3, $compra['parcelas']);
        $this->assertSame('R$ 100,00', $compra['valor_da_parcela']);
        $this->assertArrayNotHasKey('valor_da_ultima_parcela', $compra);
        $this->assertSame('R$ 300,00', $compra['total']);
        $this->assertSame('02/2027', $compra['primeira_competencia']);
        $this->assertSame('04/2027', $compra['ultima_competencia']);
    }

    public function test_total_que_nao_divide_certo_deixa_a_diferenca_na_ultima_parcela(): void
    {
        $r = $this->lancar(['value' => '100', 'value_mode' => 'total', 'quantity' => 3, 'first_period' => '2027-02', 'member' => 'Beatriz']);

        $compra = $r['resumo']['compras'][0];

        $this->assertSame('R$ 33,33', $compra['valor_da_parcela']);
        $this->assertSame('R$ 33,34', $compra['valor_da_ultima_parcela']);
        $this->assertSame('R$ 100,00', $compra['total']);
    }

    public function test_3x_de_150_por_parcela_soma_450(): void
    {
        // "3x de 150 pra beatriz no nubank, categoria mercado"
        Category::factory()->create(['name' => 'Mercado']);

        $r = $this->lancar(['value' => '150', 'value_mode' => 'per_installment', 'quantity' => 3, 'first_period' => '2027-01', 'member' => 'Beatriz', 'origin' => 'Nubank', 'category' => 'Mercado']);

        $compra = $r['resumo']['compras'][0];

        $this->assertSame('R$ 150,00', $compra['valor_da_parcela']);
        $this->assertSame('R$ 450,00', $compra['total']);
        $this->assertSame('Mercado', $compra['categoria']);
    }

    public function test_parcelado_sem_value_mode_exige_a_resposta_do_usuario(): void
    {
        $r = $this->lancar(['value' => '300', 'quantity' => 3, 'first_period' => '2027-02', 'member' => 'Beatriz']);

        $this->assertSame(['erro'], array_keys($r));
        $this->assertStringContainsString('value_mode é obrigatório', $r['erro']);
        $this->assertStringContainsString('pergunte ao usuário', $r['erro']);
        $this->assertSame(0, $this->totalDePendencias());
    }

    public function test_a_vista_nao_precisa_de_value_mode(): void
    {
        $r = $this->lancar(['value' => '45,90', 'first_period' => '2027-02', 'member' => 'Beatriz']);

        $this->pendenciaDe($r);

        $this->assertSame('R$ 45,90', $r['resumo']['compras'][0]['total']);
    }

    // ── data da compra, alertas ────────────────────────────────────────────────

    public function test_sem_data_da_compra_o_sistema_assume_hoje_e_avisa(): void
    {
        $r = $this->lancar(['value' => '10', 'first_period' => '2027-01', 'member' => 'Beatriz']);

        $pendencia = $this->pendenciaDe($r);

        $this->assertSame('2026-12-10', $pendencia->payload['purchases'][0]['date_buy']);
        $this->assertCount(1, $r['avisos_do_sistema']);
        $this->assertStringContainsString('assumiu HOJE (10/12/2026)', $r['avisos_do_sistema'][0]);
    }

    public function test_data_da_compra_muito_a_frente_cria_a_proposta_com_alerta(): void
    {
        // "…compra em 10/12/2027": mesma proposta, com o alerta de data
        $r = $this->lancar(['date_buy' => '10/12/2027'] + $this->compraDoExemplo());

        $pendencia = $this->pendenciaDe($r);

        $this->assertNotEmpty($r['alertas']);
        $this->assertSame('2027-12-10', $pendencia->payload['purchases'][0]['date_buy']);
        $this->assertNotEmpty($this->sessao->proposed()[0]->validation->warnings());
    }

    // ── cadastros: nome, apelido, id ───────────────────────────────────────────

    public function test_devedor_por_apelido_e_por_id_e_origem_por_nome_sem_acento(): void
    {
        $porApelido = $this->lancar(['member' => 'bia'] + $this->compraDoExemplo());
        $porId = $this->lancar(['member' => (string) $this->beatriz->id, 'origin' => 'NUBANK'] + $this->compraDoExemplo());

        $this->assertSame($this->beatriz->id, $this->pendenciaDe($porApelido)->payload['purchases'][0]['member_id']);
        $this->assertSame($this->nubank->id, $this->pendenciaDe($porId)->payload['purchases'][0]['origin_id']);
    }

    public function test_devedor_que_nao_existe_manda_oferecer_criar_e_nao_cria_nada(): void
    {
        // "lança 20 pra maria" (Maria não existe)
        $r = $this->lancar(['member' => 'Maria'] + $this->compraDoExemplo());

        $this->assertSame(['erro'], array_keys($r));
        $this->assertStringContainsString('Não achei devedor chamado "Maria"', $r['erro']);
        $this->assertStringContainsString('ofereça criar', $r['erro']);
        $this->assertSame(0, $this->totalDePendencias());
    }

    public function test_dois_devedores_com_o_mesmo_nome_viram_pergunta(): void
    {
        // "lança 20 pra ana" (duas Anas)
        $a = Member::factory()->create(['name' => 'Ana']);
        $b = Member::factory()->create(['name' => 'Ana']);

        $r = $this->lancar(['member' => 'ana'] + $this->compraDoExemplo());

        $this->assertStringContainsString('Mais de um cadastro de devedor se chama "ana"', $r['erro']);
        $this->assertStringContainsString("#{$a->id} Ana", $r['erro']);
        $this->assertStringContainsString("#{$b->id} Ana", $r['erro']);
        $this->assertSame(0, $this->totalDePendencias());
    }

    public function test_devedor_arquivado_e_recusado_pelo_validador_sem_criar_proposta(): void
    {
        $this->arquivar($this->beatriz);

        $r = $this->lancar($this->compraDoExemplo());

        $this->assertFalse($r['criada']);
        $this->assertStringContainsString('arquivado', implode(' ', $r['erros']));
        $this->assertSame(0, $this->totalDePendencias());
        $this->assertSame([], $this->sessao->proposed());
    }

    // ── o que falta ou está errado ─────────────────────────────────────────────

    /** @return array<string, array{0: string, 1: string}> campo que falta → trecho do erro */
    public static function camposObrigatorios(): array
    {
        return [
            'value' => ['value', 'value é obrigatório'],
            'first_period' => ['first_period', 'first_period é obrigatório'],
            'member' => ['member', 'member é obrigatório'],
        ];
    }

    #[DataProvider('camposObrigatorios')]
    public function test_campo_obrigatorio_ausente_vira_erro_em_portugues(string $campo, string $trecho): void
    {
        $item = $this->compraDoExemplo();
        unset($item[$campo]);

        $r = $this->lancar($item);

        $this->assertSame(['erro'], array_keys($r));
        $this->assertStringContainsString($trecho, $r['erro']);
        $this->assertSame(0, $this->totalDePendencias());
    }

    public function test_valor_ilegivel_e_competencia_ilegivel_dizem_qual_campo(): void
    {
        $valor = $this->lancar(['value' => 'muito'] + $this->compraDoExemplo());
        $periodo = $this->lancar(['first_period' => 'janeiro'] + $this->compraDoExemplo());
        $data = $this->lancar(['date_buy' => '10/12/26'] + $this->compraDoExemplo());

        $this->assertStringStartsWith('value:', $valor['erro']);
        $this->assertStringStartsWith('first_period:', $periodo['erro']);
        $this->assertStringStartsWith('date_buy:', $data['erro']);
        $this->assertSame(0, $this->totalDePendencias());
    }

    public function test_valor_zero_e_quantidade_zero_sao_recusados_pelo_validador(): void
    {
        $zero = $this->lancar(['value' => '0'] + $this->compraDoExemplo());
        $nenhuma = $this->lancar(['quantity' => 0] + $this->compraDoExemplo());

        foreach ([$zero, $nenhuma] as $r) {
            $this->assertFalse($r['criada']);
            $this->assertNotEmpty($r['erros']);
            $this->assertStringContainsString('Nenhuma proposta foi criada', $r['orientacao']);
        }

        $this->assertSame(0, $this->totalDePendencias());
        $this->assertSame([], $this->sessao->proposed());
    }

    public function test_descricao_vai_em_uma_linha_e_passar_de_255_e_erro_e_nao_corte(): void
    {
        $curta = $this->lancar(['description' => "  Tênis\n\n  azul  "] + $this->compraDoExemplo());
        $longa = $this->lancar(['description' => str_repeat('x', 256)] + $this->compraDoExemplo());

        $this->assertSame('Tênis azul', $this->pendenciaDe($curta)->payload['purchases'][0]['description']);
        $this->assertStringContainsString('o máximo é 255', $longa['erro']);
    }

    // ── vários itens ───────────────────────────────────────────────────────────

    public function test_dois_itens_numa_confirmacao_so(): void
    {
        $r = $this->chamarEscrita(ProposeMovementsTool::class, ['items' => [
            $this->compraDoExemplo(),
            ['value' => '20', 'first_period' => '2027-02', 'member' => 'Bia'],
        ]]);

        $pendencia = $this->pendenciaDe($r);

        $this->assertCount(2, $r['resumo']['compras']);
        $this->assertCount(2, $pendencia->payload['purchases']);
        $this->assertSame(1, $this->totalDePendencias());
    }

    public function test_erro_em_um_item_diz_qual_e_nao_cria_nenhum(): void
    {
        $r = $this->chamarEscrita(ProposeMovementsTool::class, ['items' => [
            $this->compraDoExemplo(),
            ['value' => '20', 'first_period' => '2027-02'],
        ]]);

        $this->assertStringStartsWith('Item 2: member é obrigatório', $r['erro']);
        $this->assertSame(0, $this->totalDePendencias());
    }

    public function test_items_ausente_ou_vazio_ou_grande_demais_e_erro(): void
    {
        $semItens = $this->chamarEscrita(ProposeMovementsTool::class, []);
        $vazio = $this->chamarEscrita(ProposeMovementsTool::class, ['items' => []]);
        $demais = $this->chamarEscrita(ProposeMovementsTool::class, ['items' => array_fill(0, 21, $this->compraDoExemplo())]);

        $this->assertStringContainsString('items é obrigatório', $semItens['erro']);
        $this->assertStringContainsString('items é obrigatório', $vazio['erro']);
        $this->assertStringContainsString('No máximo 20 itens', $demais['erro']);
        $this->assertSame(0, $this->totalDePendencias());
    }

    // ── sessão e permissão ─────────────────────────────────────────────────────

    public function test_a_sessao_guarda_a_pendencia_criada_para_o_handler_enviar_o_preview(): void
    {
        $r = $this->lancar($this->compraDoExemplo());

        $proposed = $this->sessao->proposed();

        $this->assertCount(1, $proposed);
        $this->assertSame($r['id'], (string) $proposed[0]->pending->getKey());
        $this->assertNull($proposed[0]->pending->message_id, 'o preview ainda não foi enviado');
    }

    public function test_quem_nao_e_admin_nao_propoe_nada(): void
    {
        $this->removerAdmins();

        $r = $this->lancar($this->compraDoExemplo());

        $this->assertSame(['erro' => 'Só quem administra o bot pode pedir alterações.'], $r);
        $this->assertSame(0, $this->totalDePendencias());
        $this->assertSame(0, Movement::query()->count());
    }
}
