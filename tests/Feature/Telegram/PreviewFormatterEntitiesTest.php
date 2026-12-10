<?php

namespace Tests\Feature\Telegram;

use App\Domain\Actions\NewEntity;
use App\Domain\Enums\EntityKind;
use App\Domain\Enums\OriginKind;
use App\Domain\Proposals\ArchiveEntityProposal;
use App\Domain\Proposals\CreateEntityProposal;
use App\Domain\Proposals\RenameEntityProposal;
use App\Domain\Proposals\UnarchiveEntityProposal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Telegram\Concerns\BuildsPreviews;
use Tests\TestCase;

/** O preview de cadastrar, renomear, arquivar e desarquivar devedor, origem e categoria (F2-06). */
class PreviewFormatterEntitiesTest extends TestCase
{
    use BuildsPreviews;
    use RefreshDatabase;

    public function test_cadastrar_devedor_com_apelidos(): void
    {
        $preview = $this->prever(new CreateEntityProposal(NewEntity::member('Maria', ['Mari', 'Mimi'])));

        $this->assertSame($this->texto(
            '➕ <b>Cadastrar devedor</b>',
            '',
            '<b>Nome:</b> Maria',
            '<b>Apelidos:</b> Mari, Mimi',
        ), $preview->text);
        $this->assertFalse($preview->truncated);
        $this->assertTrue($preview->canConfirm);
    }

    public function test_cadastrar_devedor_sem_apelidos_nao_mostra_a_linha(): void
    {
        $texto = $this->prever(new CreateEntityProposal(NewEntity::member('Maria')))->text;

        $this->assertSame("➕ <b>Cadastrar devedor</b>\n\n<b>Nome:</b> Maria", $texto);
    }

    public function test_cadastrar_categoria(): void
    {
        $texto = $this->prever(new CreateEntityProposal(NewEntity::category('Farmácia')))->text;

        $this->assertSame("➕ <b>Cadastrar categoria</b>\n\n<b>Nome:</b> Farmácia", $texto);
    }

    public function test_cadastrar_cartao_com_vencimento_e_titular(): void
    {
        $beatriz = $this->devedor('Beatriz');

        $texto = $this->prever(new CreateEntityProposal(NewEntity::origin('Nubank', OriginKind::Card, 10, $beatriz->id)))->text;

        $this->assertSame($this->texto(
            '➕ <b>Cadastrar origem</b>',
            '',
            '<b>Nome:</b> Nubank',
            '<b>Tipo:</b> cartão',
            '<b>Vencimento:</b> dia 10',
            '<b>Titular:</b> Beatriz',
        ), $texto);
    }

    public function test_cadastrar_origem_sem_vencimento_nem_titular(): void
    {
        $texto = $this->prever(new CreateEntityProposal(NewEntity::origin('Lote de dezembro', OriginKind::Batch)))->text;

        $this->assertSame("➕ <b>Cadastrar origem</b>\n\n<b>Nome:</b> Lote de dezembro\n<b>Tipo:</b> lote", $texto);
    }

    public function test_cada_tipo_de_origem_tem_o_nome_em_portugues(): void
    {
        $this->assertSame(
            ['cartão', 'banco', 'lote', 'outro'],
            array_map(fn (OriginKind $k): string => $k->label(), [OriginKind::Card, OriginKind::Bank, OriginKind::Batch, OriginKind::Other]),
        );
    }

    public function test_renomear_mostra_o_nome_de_hoje_e_o_novo(): void
    {
        $beatriz = $this->devedor('Beatriz');

        $texto = $this->prever(new RenameEntityProposal(EntityKind::Member, $beatriz->id, '  Beatriz   Silva '))->text;

        $this->assertSame($this->texto(
            '✏️ <b>Renomear devedor</b>',
            '',
            '<b>De:</b> Beatriz',
            '<b>Para:</b> Beatriz Silva',
        ), $texto);
    }

    public function test_renomear_origem_e_categoria_usam_o_nome_do_tipo(): void
    {
        $nubank = $this->origem('Nubank');
        $mercado = $this->categoria('Mercado');

        $this->assertStringStartsWith('✏️ <b>Renomear origem</b>', $this->prever(new RenameEntityProposal(EntityKind::Origin, $nubank->id, 'Nu'))->text);
        $this->assertStringStartsWith('✏️ <b>Renomear categoria</b>', $this->prever(new RenameEntityProposal(EntityKind::Category, $mercado->id, 'Feira'))->text);
    }

    public function test_arquivar_explica_que_o_historico_continua(): void
    {
        $nubank = $this->origem('Nubank');

        $texto = $this->prever(new ArchiveEntityProposal(EntityKind::Origin, $nubank->id))->text;

        $this->assertSame($this->texto(
            '📦 <b>Arquivar origem</b>',
            '',
            '<b>Nome:</b> Nubank',
            'Deixa de aparecer nas escolhas; o histórico continua.',
        ), $texto);
    }

    public function test_desarquivar_a_entidade_arquivada_ainda_mostra_o_nome(): void
    {
        $mercado = $this->categoria('Mercado');
        $this->arquivar($mercado);

        $texto = $this->prever(new UnarchiveEntityProposal(EntityKind::Category, $mercado->id))->text;

        $this->assertSame($this->texto(
            '📤 <b>Desarquivar categoria</b>',
            '',
            '<b>Nome:</b> Mercado',
            'Volta a aparecer nas escolhas.',
        ), $texto);
    }

    public function test_nomes_com_html_saem_escapados(): void
    {
        $perigosa = $this->categoria('Pão & <i>Café</i>');

        $criar = $this->prever(new CreateEntityProposal(NewEntity::member('Tom <b>x</b>', ['A&B'])))->text;
        $renomear = $this->prever(new RenameEntityProposal(EntityKind::Category, $perigosa->id, '<u>novo</u>'))->text;

        $this->assertStringContainsString('<b>Nome:</b> Tom &lt;b&gt;x&lt;/b&gt;', $criar);
        $this->assertStringContainsString('<b>Apelidos:</b> A&amp;B', $criar);
        $this->assertStringContainsString('<b>De:</b> Pão &amp; &lt;i&gt;Café&lt;/i&gt;', $renomear);
        $this->assertStringContainsString('<b>Para:</b> &lt;u&gt;novo&lt;/u&gt;', $renomear);
        $this->assertStringNotContainsString('<i>', $renomear);
    }

    public function test_entidade_que_nao_existe_aparece_como_numero(): void
    {
        $texto = $this->prever(new ArchiveEntityProposal(EntityKind::Member, 999999))->text;

        $this->assertStringContainsString('<b>Nome:</b> #999999', $texto);
    }
}
