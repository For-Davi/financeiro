<?php

namespace Tests\Feature\Telegram;

use App\Domain\Actions\MovementPatch;
use App\Domain\Proposals\DeleteMovementsProposal;
use App\Domain\Proposals\UpdateMovementsProposal;
use App\Domain\Support\Money;
use App\Domain\Support\Period;
use App\Models\Category;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Telegram\Concerns\BuildsPreviews;
use Tests\TestCase;

/**
 * O preview de alterar e apagar lançamentos (F2-06): mostra exatamente as linhas que a proposta
 * atinge, lidas do banco na ordem dos IDs, e o que vai mudar.
 */
class PreviewFormatterChangeMovementsTest extends TestCase
{
    use BuildsPreviews;
    use RefreshDatabase;

    private Member $beatriz;

    private Origin $nubank;

    private Category $mercado;

    /** @var list<int> as 3 parcelas de R$ 100,00 do mesmo grupo, na ordem 1/3, 2/3, 3/3 */
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();

        $this->beatriz = $this->devedor('Beatriz');
        $this->nubank = $this->origem('Nubank');
        $this->mercado = $this->categoria('Mercado');

        $this->ids = Movement::factory()
            ->for($this->beatriz)->for($this->nubank)->for($this->mercado)
            ->installments(3, '2027-01')
            ->create(['value' => '100.00', 'date_buy' => '2026-12-10', 'description' => null])
            ->pluck('id')->all();
    }

    private function alterar(MovementPatch $patch, ?array $ids = null): string
    {
        return $this->prever(new UpdateMovementsProposal($ids ?? $this->ids, $patch))->text;
    }

    public function test_apagar_um_grupo_mostra_as_parcelas_que_saem(): void
    {
        $preview = $this->prever(new DeleteMovementsProposal($this->ids));

        $this->assertSame($this->texto(
            '🗑️ <b>Apagar 3 lançamentos</b>',
            '',
            '<b>Devedor:</b> Beatriz',
            '<b>Origem:</b> Nubank',
            '<b>Categoria:</b> Mercado',
            '<b>Compra:</b> 10/12/2026',
            '',
            '<pre>Parc.  Período      Valor',
            '1/3    01/2027  R$ 100,00',
            '2/3    02/2027  R$ 100,00',
            '3/3    03/2027  R$ 100,00</pre>',
            '<b>Total:</b> R$ 300,00',
        ), $preview->text);
        $this->assertTrue($preview->canConfirm);
    }

    public function test_apagar_um_so_usa_o_singular(): void
    {
        $texto = $this->prever(new DeleteMovementsProposal([$this->ids[1]]))->text;

        $this->assertStringStartsWith('🗑️ <b>Apagar 1 lançamento</b>', $texto);
        $this->assertStringContainsString('<pre>Parc.  Período      Valor', $texto);
        $this->assertStringContainsString('2/3    02/2027  R$ 100,00</pre>', $texto);
        $this->assertStringContainsString('<b>Total:</b> R$ 100,00', $texto);
    }

    public function test_as_linhas_saem_na_ordem_dos_ids_da_proposta(): void
    {
        $texto = $this->prever(new DeleteMovementsProposal(array_reverse($this->ids)))->text;

        $this->assertStringContainsString("3/3    03/2027  R\$ 100,00\n2/3    02/2027  R\$ 100,00\n1/3    01/2027  R\$ 100,00</pre>", $texto);
    }

    public function test_o_valor_que_aparece_e_o_do_banco_agora(): void
    {
        Movement::query()->whereKey($this->ids[1])->update(['value' => '250.50']);

        $texto = $this->prever(new DeleteMovementsProposal($this->ids))->text;

        $this->assertStringContainsString('2/3    02/2027  R$ 250,50', $texto);
        $this->assertStringContainsString('<b>Total:</b> R$ 450,50', $texto);
    }

    public function test_lancamento_que_nao_existe_ou_foi_apagado_aparece_como_nao_encontrado(): void
    {
        Movement::query()->whereKey($this->ids[2])->delete();

        $texto = $this->prever(new DeleteMovementsProposal([$this->ids[0], $this->ids[2], 999999]))->text;

        $this->assertMatchesRegularExpression('/^#'.$this->ids[2].' +não encontrado/m', $texto, 'apagado (soft delete) não conta');
        $this->assertMatchesRegularExpression('/^#999999 +não encontrado/m', $texto);
        $this->assertMatchesRegularExpression('/^1\/3 +01\/2027 +R\$ 100,00/m', $texto);
        $this->assertStringContainsString('<b>Total:</b> R$ 100,00', $texto, 'só soma o que existe');
    }

    public function test_alterar_o_valor_mostra_o_total_de_antes_e_o_de_depois(): void
    {
        $preview = $this->prever(new UpdateMovementsProposal($this->ids, MovementPatch::none()->value(Money::of('120'))));

        $this->assertSame($this->texto(
            '✏️ <b>Alterar 3 lançamentos</b>',
            '',
            '<b>Devedor:</b> Beatriz',
            '<b>Origem:</b> Nubank',
            '<b>Categoria:</b> Mercado',
            '<b>Compra:</b> 10/12/2026',
            '',
            '<pre>Parc.  Período      Valor',
            '1/3    01/2027  R$ 100,00',
            '2/3    02/2027  R$ 100,00',
            '3/3    03/2027  R$ 100,00</pre>',
            '<b>Total:</b> R$ 300,00 → R$ 360,00',
            '',
            '<b>Vai mudar:</b>',
            '• Valor por parcela → R$ 120,00',
        ), $preview->text);
    }

    public function test_alterar_o_periodo_de_uma_linha_ou_deslocar_todas(): void
    {
        $this->assertStringContainsString('• Período → 05/2027', $this->alterar(MovementPatch::none()->period(Period::of(2027, 5)), [$this->ids[0]]));
        $this->assertStringContainsString('• Período → 1 mês para a frente', $this->alterar(MovementPatch::none()->shiftPeriod(1)));
        $this->assertStringContainsString('• Período → 2 meses para trás', $this->alterar(MovementPatch::none()->shiftPeriod(-2)));
        $this->assertStringContainsString('• Período → sem mudança', $this->alterar(MovementPatch::none()->shiftPeriod(0)));
    }

    public function test_alterar_a_data_da_compra(): void
    {
        $texto = $this->alterar(MovementPatch::none()->dateBuy(CarbonImmutable::parse('2026-12-11')));

        $this->assertStringContainsString('• Data da compra → 11/12/2026', $texto);
        $this->assertStringContainsString('<b>Total:</b> R$ 300,00'."\n", $texto, 'sem mudar o valor não há seta no total');
    }

    public function test_trocar_devedor_e_tirar_origem_e_categoria(): void
    {
        $fulano = $this->devedor('Fulano');

        $texto = $this->alterar(MovementPatch::none()->member($fulano->id)->origin(null)->category(null));

        $this->assertStringContainsString("• Devedor → Fulano\n• Origem → (nenhuma)\n• Categoria → (nenhuma)", $texto);
    }

    public function test_trocar_origem_e_categoria_mostra_os_nomes_novos(): void
    {
        $itau = $this->origem('Itaú');
        $farmacia = $this->categoria('Farmácia');

        $texto = $this->alterar(MovementPatch::none()->origin($itau->id)->category($farmacia->id));

        $this->assertStringContainsString("• Origem → Itaú\n• Categoria → Farmácia", $texto);
    }

    public function test_descricao_nova_e_apagar_a_descricao(): void
    {
        // As aspas que envolvem a descrição também saem escapadas (&quot;): o Telegram as mostra como ".
        $this->assertStringContainsString('• Descrição → &quot;tênis novo&quot;', $this->alterar(MovementPatch::none()->description('tênis novo')));
        $this->assertStringContainsString('• Descrição → &quot;tênis &lt;novo&gt;&quot;', $this->alterar(MovementPatch::none()->description('tênis <novo>')), 'escapada');
        $this->assertStringContainsString('• Descrição → (apagar)', $this->alterar(MovementPatch::none()->description(null)));
        $this->assertStringContainsString('• Descrição → (apagar)', $this->alterar(MovementPatch::none()->description('   ')), 'em branco também limpa');
    }

    public function test_patch_vazio_diz_que_nao_ha_o_que_alterar(): void
    {
        $this->assertStringContainsString('• Nada para alterar.', $this->alterar(MovementPatch::none()));
    }

    public function test_linhas_de_compras_diferentes_ganham_as_colunas_que_variam(): void
    {
        $outra = Movement::factory()->for($this->devedor('Fulano'))->for($this->nubank)->for($this->mercado)
            ->create(['value' => '20.00', 'date_buy' => '2026-12-10', 'period' => '2027-02', 'installment' => '1/1', 'description' => 'pão']);

        $texto = $this->prever(new DeleteMovementsProposal([$this->ids[0], $outra->id]))->text;

        $this->assertStringContainsString('<b>Origem:</b> Nubank', $texto);
        $this->assertStringNotContainsString('<b>Devedor:</b>', $texto, 'varia: vai para a tabela');
        $this->assertStringContainsString('<pre>Parc.  Período      Valor  Devedor', $texto);
        $this->assertStringContainsString('1/3    01/2027  R$ 100,00  Beatriz', $texto);
        $this->assertStringContainsString('1/1    02/2027   R$ 20,00  Fulano', $texto);
    }

    public function test_nomes_de_entidades_na_alteracao_saem_escapados(): void
    {
        $perigoso = $this->devedor('Tom <b>&</b>');

        $texto = $this->alterar(MovementPatch::none()->member($perigoso->id));

        $this->assertStringContainsString('• Devedor → Tom &lt;b&gt;&amp;&lt;/b&gt;', $texto);
        $this->assertStringNotContainsString('<b>&</b>', $texto);
    }
}
