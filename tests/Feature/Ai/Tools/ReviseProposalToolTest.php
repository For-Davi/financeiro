<?php

namespace Tests\Feature\Ai\Tools;

use App\Ai\Tools\ProposeDeleteMovementsTool;
use App\Ai\Tools\ProposeEntityChangeTool;
use App\Ai\Tools\ProposeMovementsTool;
use App\Ai\Tools\ProposeReceiptTool;
use App\Ai\Tools\ProposeUpdateMovementsTool;
use App\Ai\Tools\ReviseProposalTool;
use App\Domain\Enums\PendingStatus;
use App\Domain\Enums\PendingType;
use App\Domain\Proposals\InvalidProposalPayload;
use App\Models\Category;
use App\Models\Member;
use App\Models\Origin;
use App\Models\PendingAction;
use App\Models\TelegramUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ai\Tools\Concerns\CallsWriteTools;
use Tests\Feature\Domain\Actions\Concerns\MakesMovementGroups;
use Tests\TestCase;

/**
 * `revise_proposal` (F3-04): "é 2026", "muda para 12x", "era a Maria". A correção refaz a proposta com os mesmos
 * argumentos da `propose_*` do tipo dela, então vale o que vale ao propor; só enxerga propostas do mesmo usuário e
 * do mesmo chat; e com erro a proposta antiga continua como estava. Hoje = 10/12/2026. Só nomes fictícios.
 */
class ReviseProposalToolTest extends TestCase
{
    use CallsWriteTools;
    use MakesMovementGroups;
    use RefreshDatabase;

    private Member $beatriz;

    private Member $maria;

    private Origin $nubank;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararEscrita();

        $this->beatriz = Member::factory()->create(['name' => 'Beatriz']);
        $this->maria = Member::factory()->create(['name' => 'Maria']);
        $this->nubank = Origin::factory()->create(['name' => 'Nubank']);
    }

    /**
     * @param  array<string, mixed>  $mudancas
     * @return array<string, mixed>
     */
    private function revisar(string $id, array $mudancas): array
    {
        return $this->chamarEscrita(ReviseProposalTool::class, ['id' => $id] + $mudancas);
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function proporCompra(array $item = []): array
    {
        $r = $this->chamarEscrita(ProposeMovementsTool::class, ['items' => [$item + [
            'value' => '300', 'value_mode' => 'total', 'quantity' => 3, 'first_period' => '2027-01', 'date_buy' => '10/12/2026', 'member' => 'Beatriz', 'origin' => 'Nubank',
        ]]]);

        $this->pendenciaDe($r);

        return $r;
    }

    /** @return array<string, mixed> o que a pendência guarda agora (lido de novo do banco) */
    private function payloadDe(string $id): array
    {
        return PendingAction::query()->findOrFail($id)->payload;
    }

    // ── lançar compras ─────────────────────────────────────────────────────────

    public function test_corrige_a_competencia_da_primeira_parcela(): void
    {
        $id = $this->proporCompra()['id'];

        $r = $this->revisar($id, ['first_period' => '2027-03']);

        $pendencia = $this->pendenciaDe($r);

        $this->assertTrue($r['revisada']);
        $this->assertArrayNotHasKey('criada', $r);
        $this->assertSame($id, $r['id'], 'é a mesma proposta, não uma nova');
        $this->assertSame('lançar compras', $r['tipo']);
        $this->assertSame('03/2027', $r['resumo']['compras'][0]['primeira_competencia']);
        $this->assertSame('05/2027', $r['resumo']['compras'][0]['ultima_competencia']);
        $this->assertStringContainsString('AINDA NÃO foi gravada', $r['orientacao']);
        $this->assertSame(1, $this->totalDePendencias());
        $this->assertSame('2027-03', $pendencia->payload['purchases'][0]['first_period']);
        $this->assertSame(0, $this->totalDeLancamentos(), 'revisar não grava lançamentos');
    }

    public function test_o_que_nao_foi_dito_continua_como_estava(): void
    {
        $id = $this->proporCompra(['description' => 'Tênis', 'date_buy' => '05/12/2026'])['id'];

        $this->revisar($id, ['first_period' => '2027-03']);

        $this->assertEquals([
            'amount' => '300.00', 'mode' => 'total', 'quantity' => 3, 'first_period' => '2027-03', 'date_buy' => '2026-12-05',
            'member_id' => $this->beatriz->id, 'origin_id' => $this->nubank->id, 'category_id' => null, 'description' => 'Tênis',
        ], $this->payloadDe($id)['purchases'][0]);
    }

    public function test_muda_para_12x_mantendo_o_total(): void
    {
        $id = $this->proporCompra()['id'];

        $r = $this->revisar($id, ['quantity' => 12]);

        $compra = $r['resumo']['compras'][0];

        $this->assertSame(12, $compra['parcelas']);
        $this->assertSame('R$ 25,00', $compra['valor_da_parcela']);
        $this->assertSame('R$ 300,00', $compra['total']);
        $this->assertSame('12/2027', $compra['ultima_competencia']);
        $this->assertSame(12, $this->payloadDe($id)['purchases'][0]['quantity']);
    }

    public function test_era_a_maria_troca_o_devedor(): void
    {
        $id = $this->proporCompra()['id'];

        $r = $this->revisar($id, ['member' => 'maria']);

        $this->assertSame('Maria', $r['resumo']['compras'][0]['devedor']);
        $this->assertSame('Nubank', $r['resumo']['compras'][0]['origem']);
        $this->assertSame($this->maria->id, $this->payloadDe($id)['purchases'][0]['member_id']);
    }

    public function test_troca_o_valor_e_o_modo(): void
    {
        $id = $this->proporCompra()['id'];

        $r = $this->revisar($id, ['value' => '150', 'value_mode' => 'per_installment']);

        $compra = $r['resumo']['compras'][0];

        $this->assertSame('R$ 150,00', $compra['valor_da_parcela']);
        $this->assertSame('R$ 450,00', $compra['total']);
    }

    public function test_clear_tira_origem_e_descricao_e_deixa_o_resto(): void
    {
        Category::factory()->create(['name' => 'Mercado']);
        $id = $this->proporCompra(['category' => 'Mercado', 'description' => 'Tênis'])['id'];

        $r = $this->revisar($id, ['clear' => ['origin', 'description']]);

        $this->assertArrayNotHasKey('origem', $r['resumo']['compras'][0]);
        $this->assertArrayNotHasKey('descricao', $r['resumo']['compras'][0]);
        $this->assertSame('Mercado', $r['resumo']['compras'][0]['categoria']);

        $item = $this->payloadDe($id)['purchases'][0];

        $this->assertNull($item['origin_id']);
        $this->assertNull($item['description']);
        $this->assertNotNull($item['category_id']);
    }

    public function test_item_escolhe_qual_dos_itens_mudar(): void
    {
        $r = $this->chamarEscrita(ProposeMovementsTool::class, ['items' => [
            ['value' => '100', 'first_period' => '2027-01', 'member' => 'Beatriz'],
            ['value' => '200', 'first_period' => '2027-01', 'member' => 'Beatriz'],
        ]]);
        $id = $this->pendenciaDe($r)->getKey();

        $this->revisar($id, ['item' => 2, 'value' => '250']);

        $compras = $this->payloadDe($id)['purchases'];

        $this->assertSame('100.00', $compras[0]['amount']);
        $this->assertSame('250.00', $compras[1]['amount']);
    }

    public function test_sem_item_a_mudanca_vale_para_todos(): void
    {
        $r = $this->chamarEscrita(ProposeMovementsTool::class, ['items' => [
            ['value' => '100', 'first_period' => '2027-01', 'member' => 'Beatriz'],
            ['value' => '200', 'first_period' => '2027-01', 'member' => 'Beatriz'],
        ]]);
        $id = $this->pendenciaDe($r)->getKey();

        $this->revisar($id, ['first_period' => '2027-06']);

        $compras = $this->payloadDe($id)['purchases'];

        $this->assertSame(['2027-06', '2027-06'], array_column($compras, 'first_period'));
        $this->assertSame(['100.00', '200.00'], array_column($compras, 'amount'));
    }

    public function test_item_fora_da_faixa_ou_em_proposta_de_um_alvo_e_erro(): void
    {
        $dois = $this->chamarEscrita(ProposeMovementsTool::class, ['items' => [
            ['value' => '100', 'first_period' => '2027-01', 'member' => 'Beatriz'],
            ['value' => '200', 'first_period' => '2027-01', 'member' => 'Beatriz'],
        ]]);
        $idDosDois = $this->pendenciaDe($dois)->getKey();

        $grupo = $this->makeGroup(2, '2027-01', $this->beatriz);
        $alterar = $this->chamarEscrita(ProposeUpdateMovementsTool::class, ['ids' => [$grupo[0]->id], 'value' => '10']);
        $idDaAlteracao = $this->pendenciaDe($alterar)->getKey();

        $tres = $this->revisar($idDosDois, ['item' => 3, 'value' => '1']);
        $zero = $this->revisar($idDosDois, ['item' => 0, 'value' => '1']);
        $semVarios = $this->revisar($idDaAlteracao, ['item' => 1, 'value' => '20']);

        $this->assertStringContainsString('item deve ser um número de 1 a 2', $tres['erro']);
        $this->assertStringContainsString('item deve ser um número de 1 a 2', $zero['erro']);
        $this->assertStringContainsString('item só vale para propostas com vários itens', $semVarios['erro']);
    }

    // ── o que a revisão recusa ─────────────────────────────────────────────────

    public function test_sem_nenhuma_mudanca_manda_dizer_o_que_mudar(): void
    {
        $id = $this->proporCompra()['id'];

        $soId = $this->revisar($id, []);
        $vazios = $this->revisar($id, ['member' => '', 'clear' => []]);

        $this->assertStringContainsString('Diga o que mudar', $soId['erro']);
        $this->assertStringContainsString('Diga o que mudar', $vazios['erro']);
    }

    public function test_campo_que_nao_existe_no_tipo_da_proposta_e_erro_com_a_lista_dos_que_existem(): void
    {
        $compra = $this->proporCompra()['id'];
        $recebimento = $this->chamarEscrita(ProposeReceiptTool::class, ['items' => [['member' => 'Beatriz', 'value' => '50', 'period' => '2026-12']]]);

        $deslocar = $this->revisar($compra, ['shift_months' => 1]);
        $parcelas = $this->revisar($this->pendenciaDe($recebimento)->getKey(), ['quantity' => 3]);

        $this->assertStringContainsString('O campo shift_months não se aplica a esta proposta (lançar compras)', $deslocar['erro']);
        $this->assertStringContainsString('first_period', $deslocar['erro'], 'lista os campos que valem');
        $this->assertStringContainsString('O campo quantity não se aplica a esta proposta (registrar recebimentos)', $parcelas['erro']);
        $this->assertSame('2027-01', $this->payloadDe($compra)['purchases'][0]['first_period']);
    }

    public function test_trocar_e_tirar_o_mesmo_campo_ao_mesmo_tempo_e_erro(): void
    {
        $id = $this->proporCompra(['description' => 'Tênis'])['id'];

        $r = $this->revisar($id, ['description' => 'Outro', 'clear' => ['description']]);

        $this->assertSame('description: não dá para trocar e tirar ao mesmo tempo.', $r['erro']);
    }

    public function test_clear_com_campo_que_o_tipo_nao_deixa_tirar_e_erro(): void
    {
        $id = $this->proporCompra()['id'];

        $r = $this->revisar($id, ['clear' => ['payday']]);

        $this->assertArrayHasKey('erro', $r);
        $this->assertSame(0, $this->totalDeLancamentos());
    }

    public function test_revisao_invalida_deixa_a_proposta_antiga_como_estava(): void
    {
        $id = $this->proporCompra()['id'];
        $antes = $this->payloadDe($id);

        $periodo = $this->revisar($id, ['first_period' => 'banana']);
        $inexistente = $this->revisar($id, ['member' => 'Ciclano']);
        $zero = $this->revisar($id, ['quantity' => 0]);

        $this->assertStringStartsWith('first_period:', $periodo['erro']);
        $this->assertStringContainsString('Não achei devedor chamado "Ciclano"', $inexistente['erro']);
        $this->assertFalse($zero['revisada']);
        $this->assertNotEmpty($zero['erros']);
        $this->assertStringContainsString('Nada mudou', $zero['orientacao']);
        $this->assertSame($antes, $this->payloadDe($id));
        $this->assertCount(1, $this->sessao->proposed(), 'só a criação ficou registrada na sessão');
    }

    // ── quem pode revisar ──────────────────────────────────────────────────────

    public function test_id_que_nao_e_uuid_ou_nao_existe_e_erro(): void
    {
        $semId = $this->chamarEscrita(ReviseProposalTool::class, ['value' => '10']);
        $texto = $this->revisar('banana', ['value' => '10']);
        $inexistente = $this->revisar((string) Str::uuid(), ['value' => '10']);

        $this->assertStringContainsString('id deve ser o id da proposta', $semId['erro']);
        $this->assertStringContainsString('id deve ser o id da proposta', $texto['erro']);
        $this->assertStringContainsString('Não encontrei essa proposta neste chat', $inexistente['erro']);
    }

    public function test_proposta_de_outro_usuario_ou_de_outro_chat_e_igual_a_nao_existir(): void
    {
        $outro = TelegramUser::factory()->admin()->create();
        $this->tornarAdmin($outro);

        // outro usuário, o mesmo chat
        $doOutro = $this->servico->propose($outro, (int) $this->autor->telegram_id, $this->propostaDeLancar($this->beatriz))->pending;
        // o mesmo usuário, outro chat
        $deOutroChat = $this->servico->propose($this->autor, 999, $this->propostaDeLancar($this->beatriz))->pending;

        $a = $this->revisar((string) $doOutro->getKey(), ['member' => 'Maria']);
        $b = $this->revisar((string) $deOutroChat->getKey(), ['member' => 'Maria']);
        $naoExiste = $this->revisar((string) Str::uuid(), ['member' => 'Maria']);

        $this->assertSame($naoExiste, $a, 'não revela que a proposta existe');
        $this->assertSame($naoExiste, $b);
        $this->assertSame($this->beatriz->id, $this->payloadDe((string) $doOutro->getKey())['purchases'][0]['member_id']);
        $this->assertSame($this->beatriz->id, $this->payloadDe((string) $deOutroChat->getKey())['purchases'][0]['member_id']);
        $this->assertSame([], $this->sessao->proposed());
    }

    public function test_proposta_confirmada_cancelada_ou_vencida_nao_se_revisa(): void
    {
        $confirmada = $this->proporCompra()['id'];
        $cancelada = $this->proporCompra()['id'];
        $vencida = $this->proporCompra()['id'];

        $this->servico->confirm($confirmada, (int) $this->autor->telegram_id);
        $this->servico->cancel($cancelada, (int) $this->autor->telegram_id);
        PendingAction::query()->whereKey($vencida)->update(['expires_at' => now()->subMinute()]);

        $linhas = $this->totalDeLancamentos();

        foreach ([$confirmada, $cancelada, $vencida] as $id) {
            $antes = $this->payloadDe($id);

            $r = $this->revisar($id, ['member' => 'Maria']);

            $this->assertArrayHasKey('erro', $r);
            $this->assertNotSame('', $r['erro']);
            $this->assertSame($antes, $this->payloadDe($id));
        }

        $this->assertSame($linhas, $this->totalDeLancamentos(), 'revisar nunca grava');
        $this->assertSame(PendingStatus::Confirmed, PendingAction::query()->findOrFail($confirmada)->status);
    }

    public function test_quem_nao_e_mais_admin_nao_revisa(): void
    {
        $id = $this->proporCompra()['id'];

        $this->removerAdmins();

        $r = $this->revisar($id, ['member' => 'Maria']);

        $this->assertArrayHasKey('erro', $r);
        $this->assertSame($this->beatriz->id, $this->payloadDe($id)['purchases'][0]['member_id']);
    }

    public function test_payload_ilegivel_vira_frase_limpa_e_e_reportado(): void
    {
        Exceptions::fake();

        $id = $this->proporCompra()['id'];
        PendingAction::query()->whereKey($id)->update(['payload' => json_encode(['nada' => 'a ver'])]);

        $r = $this->revisar($id, ['member' => 'Maria']);

        $this->assertStringContainsString('Não consegui ler essa proposta', $r['erro']);
        $this->assertStringContainsString('cancelá-la', $r['erro']);
        Exceptions::assertReported(InvalidProposalPayload::class);
    }

    // ── a mensagem do bot e a sessão ───────────────────────────────────────────

    public function test_a_mensagem_ja_enviada_continua_a_mesma_e_a_sessao_guarda_uma_so_vez(): void
    {
        $id = $this->proporCompra()['id'];
        PendingAction::query()->whereKey($id)->update(['message_id' => 555]);

        $this->revisar($id, ['first_period' => '2027-02']);
        $this->revisar($id, ['first_period' => '2027-03']);

        $propostas = $this->sessao->proposed();

        $this->assertCount(1, $propostas, 'criada e revisada duas vezes: é uma proposta só');
        $this->assertEquals(555, $propostas[0]->pending->message_id, 'com message_id o handler edita a mensagem em vez de enviar outra');
        $this->assertSame('2027-03', $propostas[0]->pending->payload['purchases'][0]['first_period']);
    }

    public function test_revisar_recomeca_o_prazo_da_proposta(): void
    {
        $id = $this->proporCompra()['id'];
        PendingAction::query()->whereKey($id)->update(['expires_at' => now()->addMinute()]);

        $this->revisar($id, ['member' => 'Maria']);

        $this->assertTrue(PendingAction::query()->findOrFail($id)->expires_at->greaterThan(now()->addMinutes(10)));
    }

    // ── alterar lançamentos e recebimentos ─────────────────────────────────────

    public function test_corrige_o_valor_de_uma_alteracao_e_acrescenta_outra_mudanca(): void
    {
        $grupo = $this->makeGroup(2, '2027-01', $this->beatriz);
        $id = $this->pendenciaDe($this->chamarEscrita(ProposeUpdateMovementsTool::class, ['ids' => [$grupo[0]->id], 'value' => '50']))->getKey();

        $r = $this->revisar($id, ['value' => '60', 'description' => 'Ajuste']);

        $this->assertEquals(['valor_por_parcela' => 'R$ 60,00', 'descricao' => 'Ajuste'], $r['resumo']['mudancas']);
        $this->assertSame(['ids' => [$grupo[0]->id], 'changes' => ['value' => '60.00', 'description' => 'Ajuste']], $this->payloadDe($id));
    }

    public function test_troca_os_ids_atingidos_e_tira_um_campo_que_ja_estava_na_alteracao(): void
    {
        $grupo = $this->makeGroup(2, '2027-01', $this->beatriz);
        $id = $this->pendenciaDe($this->chamarEscrita(ProposeUpdateMovementsTool::class, ['ids' => [$grupo[0]->id], 'value' => '50', 'description' => 'Ajuste']))->getKey();

        $r = $this->revisar($id, ['ids' => [$grupo[1]->id], 'clear' => ['description']]);

        $this->assertSame(1, $r['resumo']['linhas_atingidas']);
        $this->assertSame([$grupo[1]->id], $this->payloadDe($id)['ids']);
        $this->assertSame(['value' => '50.00', 'description' => null], $this->payloadDe($id)['changes']);
    }

    public function test_competencia_e_deslocamento_se_substituem(): void
    {
        $grupo = $this->makeGroup(2, '2027-01', $this->beatriz);
        $id = $this->pendenciaDe($this->chamarEscrita(ProposeUpdateMovementsTool::class, ['ids' => [$grupo[0]->id], 'period' => '2027-05']))->getKey();

        $this->revisar($id, ['shift_months' => 2]);

        $this->assertSame(['shift_months' => 2], $this->payloadDe($id)['changes']);

        $this->revisar($id, ['period' => '2027-07']);

        $this->assertSame(['period' => '2027-07'], $this->payloadDe($id)['changes']);
    }

    public function test_corrige_o_recebimento(): void
    {
        $r = $this->chamarEscrita(ProposeReceiptTool::class, ['items' => [['member' => 'Beatriz', 'value' => '300', 'period' => '2026-12']]]);
        $id = $this->pendenciaDe($r)->getKey();

        $revisada = $this->revisar($id, ['period' => '2027-01', 'description' => 'Pix']);

        $this->assertSame('01/2027', $revisada['resumo']['recebimentos'][0]['competencia']);
        $this->assertEquals([
            'value' => '300.00', 'period' => '2027-01', 'date_receipt' => '2026-12-10', 'member_id' => $this->beatriz->id, 'description' => 'Pix',
        ], $this->payloadDe($id)['receipts'][0]);
    }

    // ── apagar ─────────────────────────────────────────────────────────────────

    public function test_apagar_aceita_so_trocar_os_ids(): void
    {
        $grupo = $this->makeGroup(3, '2027-01', $this->beatriz);
        $id = $this->pendenciaDe($this->chamarEscrita(ProposeDeleteMovementsTool::class, ['ids' => [$grupo[0]->id, $grupo[1]->id]]))->getKey();

        $r = $this->revisar($id, ['ids' => [$grupo[1]->id]]);
        $campo = $this->revisar($id, ['value' => '10']);
        $nada = $this->revisar($id, []);

        $this->assertSame(1, $r['resumo']['linhas_atingidas']);
        $this->assertSame(['ids' => [$grupo[1]->id]], $this->payloadDe($id));
        $this->assertStringContainsString('O campo value não se aplica', $campo['erro']);
        $this->assertStringContainsString('Diga o que mudar', $nada['erro']);
    }

    // ── cadastros ──────────────────────────────────────────────────────────────

    public function test_corrige_o_nome_de_um_cadastro_a_criar(): void
    {
        $id = $this->pendenciaDe($this->chamarEscrita(ProposeEntityChangeTool::class, ['kind' => 'category', 'operation' => 'create', 'name' => 'Farmacia']))->getKey();

        $r = $this->revisar($id, ['name' => 'Farmácia']);

        $this->assertSame(['acao' => 'criar categoria', 'nome' => 'Farmácia'], $r['resumo']);
        $this->assertSame(['kind' => 'category', 'name' => 'Farmácia'], $this->payloadDe($id));
    }

    public function test_corrige_tipo_vencimento_e_titular_de_uma_origem_a_criar(): void
    {
        $id = $this->pendenciaDe($this->chamarEscrita(ProposeEntityChangeTool::class, [
            'kind' => 'origin', 'operation' => 'create', 'name' => 'Itaú', 'origin_kind' => 'bank', 'payday' => 5, 'holder' => 'Beatriz',
        ]))->getKey();

        $this->revisar($id, ['origin_kind' => 'card', 'payday' => 12, 'holder' => 'Maria']);

        $this->assertEquals(
            ['kind' => 'origin', 'name' => 'Itaú', 'origin_kind' => 'card', 'payday' => 12, 'member_id' => $this->maria->id],
            $this->payloadDe($id),
        );

        $this->revisar($id, ['clear' => ['payday', 'holder']]);

        $this->assertEquals(
            ['kind' => 'origin', 'name' => 'Itaú', 'origin_kind' => 'card', 'payday' => null, 'member_id' => null],
            $this->payloadDe($id),
        );
    }

    public function test_corrige_apelidos_de_um_devedor_a_criar_e_nome_que_ja_existe_e_recusado(): void
    {
        $id = $this->pendenciaDe($this->chamarEscrita(ProposeEntityChangeTool::class, ['kind' => 'member', 'operation' => 'create', 'name' => 'Carla', 'aliases' => ['Ca']]))->getKey();

        $this->revisar($id, ['aliases' => ['Carlinha']]);
        $repetido = $this->revisar($id, ['name' => 'beatriz']);

        $this->assertSame(['kind' => 'member', 'name' => 'Carla', 'aliases' => ['Carlinha']], $this->payloadDe($id));
        $this->assertStringContainsString('já existe devedor «Beatriz»', $repetido['erro']);
    }

    public function test_corrige_o_novo_nome_de_uma_renomeacao(): void
    {
        $id = $this->pendenciaDe($this->chamarEscrita(ProposeEntityChangeTool::class, ['kind' => 'member', 'operation' => 'rename', 'target' => 'Beatriz', 'name' => 'Bia S.']))->getKey();

        $r = $this->revisar($id, ['name' => 'Beatriz Souza']);

        $this->assertSame(['acao' => 'renomear devedor', 'de' => 'Beatriz', 'para' => 'Beatriz Souza'], $r['resumo']);
        $this->assertEquals(['kind' => 'member', 'id' => $this->beatriz->id, 'name' => 'Beatriz Souza'], $this->payloadDe($id));
    }

    #[DataProvider('propostasSemCorrecao')]
    public function test_arquivar_e_desarquivar_nao_tem_o_que_corrigir(string $operacao): void
    {
        $categoria = Category::factory()->create(['name' => 'Mercado']);

        if ($operacao === 'unarchive') {
            $this->arquivar($categoria);
        }

        $id = $this->pendenciaDe($this->chamarEscrita(ProposeEntityChangeTool::class, ['kind' => 'category', 'operation' => $operacao, 'target' => 'Mercado']))->getKey();

        $r = $this->revisar($id, ['name' => 'Outro']);

        $this->assertStringContainsString('não tem o que corrigir', $r['erro']);
        $this->assertStringContainsString('Cancelar', $r['erro']);
        $this->assertSame(PendingType::from($operacao.'_entity'), PendingAction::query()->findOrFail($id)->type);
    }

    /** @return array<string, array{0: string}> */
    public static function propostasSemCorrecao(): array
    {
        return ['arquivar' => ['archive'], 'desarquivar' => ['unarchive']];
    }
}
