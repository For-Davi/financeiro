<?php

namespace Tests\Feature\Telegram;

use App\Domain\Actions\ReceiptPatch;
use App\Domain\Proposals\CreateReceiptsProposal;
use App\Domain\Proposals\DeleteReceiptsProposal;
use App\Domain\Proposals\UpdateReceiptsProposal;
use App\Domain\Support\Money;
use App\Domain\Support\Period;
use App\Models\Member;
use App\Models\Receipt;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Telegram\Concerns\BuildsPreviews;
use Tests\TestCase;

/** O preview de registrar, alterar e apagar recebimentos (F2-06). */
class PreviewFormatterReceiptsTest extends TestCase
{
    use BuildsPreviews;
    use RefreshDatabase;

    private function recebimentoGravado(Member $devedor, string $valor, string $periodo, string $data = '2026-12-10', ?string $descricao = null): Receipt
    {
        return Receipt::factory()->for($devedor)->create([
            'value' => $valor,
            'period' => $periodo,
            'date_receipt' => $data,
            'description' => $descricao,
        ]);
    }

    public function test_fulano_pagou_300_em_dezembro(): void
    {
        $preview = $this->prever(new CreateReceiptsProposal($this->recebimento($this->devedor('Fulano'))));

        $this->assertSame($this->texto(
            '💰 <b>Registrar recebimento</b>',
            '',
            '<b>Devedor:</b> Fulano',
            '<b>Recebido em:</b> 10/12/2026',
            '',
            '<pre>Período      Valor',
            '12/2026  R$ 300,00</pre>',
            '<b>Total:</b> R$ 300,00',
        ), $preview->text);
        $this->assertTrue($preview->canConfirm);
    }

    public function test_descricao_do_recebimento_vai_para_o_cabecalho(): void
    {
        $texto = $this->prever(new CreateReceiptsProposal($this->recebimento($this->devedor(), descricao: 'pix do almoço')))->text;

        $this->assertStringContainsString("<b>Recebido em:</b> 10/12/2026\n<b>Descrição:</b> pix do almoço\n", $texto);
    }

    public function test_varios_recebimentos_numa_tabela_com_o_devedor_em_coluna(): void
    {
        $preview = $this->prever(new CreateReceiptsProposal(
            $this->recebimento($this->devedor('Fulano'), '300', '2026-12'),
            $this->recebimento($this->devedor('Beatriz'), '200', '2027-01'),
        ));

        $this->assertSame($this->texto(
            '💰 <b>Registrar 2 recebimentos</b>',
            '',
            '<b>Recebido em:</b> 10/12/2026',
            '',
            '<pre>Período      Valor  Devedor',
            '12/2026  R$ 300,00  Fulano',
            '01/2027  R$ 200,00  Beatriz</pre>',
            '2 recebimentos · <b>Total:</b> R$ 500,00',
        ), $preview->text);
    }

    public function test_nome_do_devedor_sai_escapado(): void
    {
        $texto = $this->prever(new CreateReceiptsProposal($this->recebimento($this->devedor('A & <B>'))))->text;

        $this->assertStringContainsString('<b>Devedor:</b> A &amp; &lt;B&gt;', $texto);
    }

    public function test_alterar_recebimentos_mostra_as_linhas_o_total_e_o_que_muda(): void
    {
        $fulano = $this->devedor('Fulano');
        $a = $this->recebimentoGravado($fulano, '300.00', '2026-11', descricao: 'pix');
        $b = $this->recebimentoGravado($fulano, '150.00', '2026-12', descricao: 'pix');

        $preview = $this->prever(new UpdateReceiptsProposal(
            [$a->id, $b->id],
            ReceiptPatch::none()->value(Money::of('250'))->period(Period::of(2027, 2))->description(null),
        ));

        $this->assertSame($this->texto(
            '✏️ <b>Alterar 2 recebimentos</b>',
            '',
            '<b>Devedor:</b> Fulano',
            '<b>Recebido em:</b> 10/12/2026',
            '<b>Descrição:</b> pix',
            '',
            '<pre>Período      Valor',
            '11/2026  R$ 300,00',
            '12/2026  R$ 150,00</pre>',
            '<b>Total:</b> R$ 450,00 → R$ 500,00',
            '',
            '<b>Vai mudar:</b>',
            '• Valor → R$ 250,00',
            '• Período → 02/2027',
            '• Descrição → (apagar)',
        ), $preview->text);
    }

    public function test_alterar_data_e_devedor_do_recebimento(): void
    {
        $recebimento = $this->recebimentoGravado($this->devedor('Fulano'), '300.00', '2026-12');
        $beatriz = $this->devedor('Beatriz');

        $texto = $this->prever(new UpdateReceiptsProposal(
            [$recebimento->id],
            ReceiptPatch::none()->dateReceipt(CarbonImmutable::parse('2026-12-11'))->member($beatriz->id),
        ))->text;

        $this->assertStringContainsString("• Recebido em → 11/12/2026\n• Devedor → Beatriz", $texto);
        $this->assertStringStartsWith('✏️ <b>Alterar 1 recebimento</b>', $texto);
    }

    public function test_apagar_recebimentos(): void
    {
        $fulano = $this->devedor('Fulano');
        $a = $this->recebimentoGravado($fulano, '300.00', '2026-11');
        $b = $this->recebimentoGravado($fulano, '150.00', '2026-12');

        $preview = $this->prever(new DeleteReceiptsProposal([$a->id, $b->id]));

        $this->assertSame($this->texto(
            '🗑️ <b>Apagar 2 recebimentos</b>',
            '',
            '<b>Devedor:</b> Fulano',
            '<b>Recebido em:</b> 10/12/2026',
            '',
            '<pre>Período      Valor',
            '11/2026  R$ 300,00',
            '12/2026  R$ 150,00</pre>',
            '<b>Total:</b> R$ 450,00',
        ), $preview->text);
    }

    public function test_recebimento_que_nao_existe_ou_foi_apagado_aparece_como_nao_encontrado(): void
    {
        $gravado = $this->recebimentoGravado($this->devedor('Fulano'), '300.00', '2026-12');
        $apagado = $this->recebimentoGravado($this->devedor('Beatriz'), '100.00', '2026-12');
        $apagado->delete();

        $texto = $this->prever(new DeleteReceiptsProposal([$gravado->id, $apagado->id, 999999]))->text;

        $this->assertSame(2, substr_count($texto, 'não encontrado'), 'o apagado (soft delete) e o inexistente');
        $this->assertMatchesRegularExpression('/^12\/2026 +R\$ 300,00/m', $texto);
        $this->assertStringContainsString('<b>Total:</b> R$ 300,00', $texto, 'só soma o que existe');
    }
}
