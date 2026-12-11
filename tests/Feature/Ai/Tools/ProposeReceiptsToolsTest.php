<?php

namespace Tests\Feature\Ai\Tools;

use App\Ai\Tools\ProposeDeleteReceiptTool;
use App\Ai\Tools\ProposeReceiptTool;
use App\Ai\Tools\ProposeUpdateReceiptTool;
use App\Domain\Enums\PendingType;
use App\Models\Member;
use App\Models\Receipt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Ai\Tools\Concerns\CallsWriteTools;
use Tests\TestCase;

/**
 * `propose_receipt`, `propose_update_receipt` e `propose_delete_receipt` (F3-04). O recebimento sem competência é
 * recusado (o agente pergunta), e nenhuma delas grava um recebimento. Hoje = 10/12/2026. Só nomes fictícios.
 */
class ProposeReceiptsToolsTest extends TestCase
{
    use CallsWriteTools;
    use RefreshDatabase;

    private Member $fulano;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararEscrita();

        $this->fulano = Member::factory()->create(['name' => 'Fulano']);
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function receber(array $item): array
    {
        return $this->chamarEscrita(ProposeReceiptTool::class, ['items' => [$item]]);
    }

    private function recebimentoNoBanco(string $valor = '300.00', ?string $descricao = null): Receipt
    {
        return Receipt::factory()->for($this->fulano)->create(['value' => $valor, 'period' => '2026-12', 'date_receipt' => '2026-12-01', 'description' => $descricao]);
    }

    // ── propose_receipt ────────────────────────────────────────────────────────

    public function test_fulano_pagou_300_vira_uma_proposta_de_recebimento(): void
    {
        // "fulano me pagou 300 hoje" (depois de o usuário dizer a competência)
        $r = $this->receber(['member' => 'fulano', 'value' => '300', 'period' => '2026-12']);

        $pendencia = $this->pendenciaDe($r);

        $this->assertSame('registrar recebimentos', $r['tipo']);
        $this->assertSame([[
            'devedor' => 'Fulano', 'valor' => 'R$ 300,00', 'competencia' => '12/2026', 'data_do_recebimento' => '10/12/2026',
        ]], $r['resumo']['recebimentos']);
        $this->assertSame(PendingType::CreateReceipts, $pendencia->type);
        $this->assertEquals([
            'value' => '300.00', 'period' => '2026-12', 'date_receipt' => '2026-12-10', 'member_id' => $this->fulano->id, 'description' => null,
        ], $pendencia->payload['receipts'][0]);
        $this->assertSame(0, $this->totalDeRecebimentos(), 'a tool nunca grava recebimentos');
        $this->assertSame(0, $this->totalDeAuditorias());
    }

    public function test_sem_data_do_recebimento_assume_hoje_e_avisa_e_com_data_nao_avisa(): void
    {
        $assumida = $this->receber(['member' => 'Fulano', 'value' => '300', 'period' => '2026-12']);
        $dita = $this->receber(['member' => 'Fulano', 'value' => '300', 'period' => '2026-12', 'date_receipt' => '05/12/2026']);

        $this->assertStringContainsString('A data do recebimento não foi dita', $assumida['avisos_do_sistema'][0]);
        $this->assertStringContainsString('HOJE (10/12/2026)', $assumida['avisos_do_sistema'][0]);
        $this->assertArrayNotHasKey('avisos_do_sistema', $dita);
        $this->assertSame('2026-12-05', $this->pendenciaDe($dita)->payload['receipts'][0]['date_receipt']);
    }

    public function test_sem_competencia_a_tool_manda_perguntar_ao_usuario(): void
    {
        $r = $this->receber(['member' => 'Fulano', 'value' => '300']);

        $this->assertSame(['erro'], array_keys($r));
        $this->assertStringContainsString('period é obrigatório', $r['erro']);
        $this->assertStringContainsString('Pergunte', $r['erro']);
        $this->assertSame(0, $this->totalDePendencias());
    }

    public function test_devedor_valor_e_nome_que_nao_existe(): void
    {
        $semDevedor = $this->receber(['value' => '300', 'period' => '2026-12']);
        $semValor = $this->receber(['member' => 'Fulano', 'period' => '2026-12']);
        $inexistente = $this->receber(['member' => 'Ciclano', 'value' => '300', 'period' => '2026-12']);

        $this->assertStringContainsString('member é obrigatório', $semDevedor['erro']);
        $this->assertStringContainsString('value é obrigatório', $semValor['erro']);
        $this->assertStringContainsString('Não achei devedor chamado "Ciclano"', $inexistente['erro']);
        $this->assertSame(0, $this->totalDePendencias());
    }

    public function test_valor_zero_e_recusado_pelo_validador_sem_criar_proposta(): void
    {
        $r = $this->receber(['member' => 'Fulano', 'value' => '0', 'period' => '2026-12']);

        $this->assertFalse($r['criada']);
        $this->assertNotEmpty($r['erros']);
        $this->assertSame(0, $this->totalDePendencias());
    }

    public function test_dois_recebimentos_numa_confirmacao_e_erro_de_item_diz_qual(): void
    {
        $ok = $this->chamarEscrita(ProposeReceiptTool::class, ['items' => [
            ['member' => 'Fulano', 'value' => '100', 'period' => '2027-01'],
            ['member' => 'Fulano', 'value' => '100', 'period' => '2027-02', 'description' => 'Pix'],
        ]]);
        $falha = $this->chamarEscrita(ProposeReceiptTool::class, ['items' => [
            ['member' => 'Fulano', 'value' => '100', 'period' => '2027-01'],
            ['member' => 'Fulano', 'value' => '100'],
        ]]);

        $this->assertCount(2, $this->pendenciaDe($ok)->payload['receipts']);
        $this->assertStringStartsWith('Item 2: period é obrigatório', $falha['erro']);
        $this->assertSame(1, $this->totalDePendencias(), 'só a primeira chamada criou proposta');
    }

    public function test_quem_nao_e_admin_nao_propoe_recebimento(): void
    {
        $this->removerAdmins();

        $r = $this->receber(['member' => 'Fulano', 'value' => '300', 'period' => '2026-12']);

        $this->assertSame(['erro' => 'Só quem administra o bot pode pedir alterações.'], $r);
        $this->assertSame(0, $this->totalDePendencias());
    }

    // ── propose_update_receipt ─────────────────────────────────────────────────

    public function test_altera_valor_e_competencia_de_um_recebimento(): void
    {
        $recebimento = $this->recebimentoNoBanco();

        $r = $this->chamarEscrita(ProposeUpdateReceiptTool::class, ['ids' => [$recebimento->id], 'value' => '350', 'period' => '2027-01']);

        $pendencia = $this->pendenciaDe($r);

        $this->assertSame('alterar recebimentos', $r['tipo']);
        $this->assertSame(['valor' => 'R$ 350,00', 'competencia' => '01/2027'], $r['resumo']['mudancas']);
        $this->assertSame(PendingType::UpdateReceipts, $pendencia->type);
        $this->assertSame(['ids' => [$recebimento->id], 'changes' => ['value' => '350.00', 'period' => '2027-01']], $pendencia->payload);
        $this->assertSame('300.00', $recebimento->fresh()->value, 'propor não muda o recebimento');
    }

    public function test_tira_a_descricao_com_clear_e_nao_aceita_trocar_e_tirar_juntos(): void
    {
        $recebimento = $this->recebimentoNoBanco(descricao: 'Pix');

        $tira = $this->chamarEscrita(ProposeUpdateReceiptTool::class, ['ids' => [$recebimento->id], 'clear' => ['description']]);
        $conflito = $this->chamarEscrita(ProposeUpdateReceiptTool::class, ['ids' => [$recebimento->id], 'description' => 'X', 'clear' => ['description']]);

        $this->assertSame(['description' => null], $this->pendenciaDe($tira)->payload['changes']);
        $this->assertSame('description: não dá para trocar e tirar ao mesmo tempo.', $conflito['erro']);
    }

    public function test_alterar_recebimento_exige_ids_e_alguma_mudanca(): void
    {
        $recebimento = $this->recebimentoNoBanco();

        $semIds = $this->chamarEscrita(ProposeUpdateReceiptTool::class, ['value' => '10']);
        $semMudanca = $this->chamarEscrita(ProposeUpdateReceiptTool::class, ['ids' => [$recebimento->id]]);

        $this->assertStringContainsString('ids é obrigatório', $semIds['erro']);
        $this->assertStringContainsString('Diga o que mudar', $semMudanca['erro']);
        $this->assertSame(0, $this->totalDePendencias());
    }

    public function test_recebimento_que_nao_existe_e_recusado_pelo_validador(): void
    {
        $r = $this->chamarEscrita(ProposeUpdateReceiptTool::class, ['ids' => [999999], 'value' => '10']);

        $this->assertFalse($r['criada']);
        $this->assertStringContainsString('não existe', implode(' ', $r['erros']));
        $this->assertSame(0, $this->totalDePendencias());
    }

    // ── propose_delete_receipt ─────────────────────────────────────────────────

    public function test_apagar_recebimentos_soma_e_nao_apaga_nada(): void
    {
        $a = $this->recebimentoNoBanco('300.00');
        $b = $this->recebimentoNoBanco('50.50');

        $r = $this->chamarEscrita(ProposeDeleteReceiptTool::class, ['ids' => [$a->id, $b->id]]);

        $pendencia = $this->pendenciaDe($r);

        $this->assertSame('apagar recebimentos', $r['tipo']);
        $this->assertSame(2, $r['resumo']['linhas_atingidas']);
        $this->assertSame('R$ 350,50', $r['resumo']['soma_das_linhas']);
        $this->assertSame(PendingType::DeleteReceipts, $pendencia->type);
        $this->assertSame(['ids' => [$a->id, $b->id]], $pendencia->payload);
        $this->assertSame(0, Receipt::onlyTrashed()->count());
    }

    public function test_apagar_exige_ids_e_recusa_o_que_ja_foi_apagado(): void
    {
        $apagado = $this->recebimentoNoBanco();
        $apagado->delete();

        $semIds = $this->chamarEscrita(ProposeDeleteReceiptTool::class, []);
        $jaApagado = $this->chamarEscrita(ProposeDeleteReceiptTool::class, ['ids' => [$apagado->id]]);

        $this->assertStringContainsString('ids é obrigatório', $semIds['erro']);
        $this->assertFalse($jaApagado['criada']);
        $this->assertSame(0, $this->totalDePendencias());
    }
}
