<?php

namespace Tests\Feature\Telegram;

use App\Domain\Actions\MovementPatch;
use App\Domain\Actions\NewEntity;
use App\Domain\Actions\ReceiptPatch;
use App\Domain\Enums\DecisionStatus;
use App\Domain\Enums\EntityKind;
use App\Domain\Proposals\ArchiveEntityProposal;
use App\Domain\Proposals\CreateEntityProposal;
use App\Domain\Proposals\CreateReceiptsProposal;
use App\Domain\Proposals\DeleteMovementsProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\RenameEntityProposal;
use App\Domain\Proposals\UndoProposal;
use App\Domain\Proposals\UpdateMovementsProposal;
use App\Domain\Proposals\UpdateReceiptsProposal;
use App\Domain\Services\ProposalRunner;
use App\Domain\Support\Money;
use App\Models\Category;
use App\Models\Member;
use App\Models\Movement;
use App\Models\PendingAction;
use App\Models\Receipt;
use App\Telegram\Formatters\Preview;
use App\Telegram\Formatters\PreviewFormatter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Domain\Concerns\MakesPendingActions;
use Tests\TestCase;

/**
 * O preview do `/desfazer` (F2-09, rodada 2): o que o usuário lê antes de clicar em ✅. Sai do plano do
 * desfazer (o mesmo que confere a gravação) e do banco, nunca de texto de ninguém. Banco
 * `financeiro_test`; só nomes fictícios.
 */
class PreviewFormatterUndoTest extends TestCase
{
    use MakesPendingActions;
    use RefreshDatabase;

    private Member $beatriz;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararServico();
        $this->beatriz = Member::factory()->create(['name' => 'Beatriz']);
    }

    /** Propõe e confirma como o autor; passa 1 minuto depois, para as ações terem horários diferentes. */
    private function confirmar(Proposal $proposta): PendingAction
    {
        $pendencia = $this->propor($proposta);
        $resultado = $this->servico->confirm($pendencia->id, $this->autor->telegram_id);

        $this->assertSame(DecisionStatus::Confirmed, $resultado->status, (string) $resultado->message);
        $this->travel(1)->minutes();

        return $pendencia->fresh();
    }

    /** O preview de desfazer a ação, com os erros e alertas que a validação dá agora (como o `PreviewSender`). */
    private function previewDeDesfazer(PendingAction $alvo): Preview
    {
        $proposta = new UndoProposal($alvo->id, $this->autor->id);
        $validacao = $this->app->make(ProposalRunner::class)->validate($proposta);

        return (new PreviewFormatter)->format($proposta, $validacao);
    }

    private function quando(PendingAction $acao): string
    {
        return $acao->executed_at->format('d/m/Y H:i');
    }

    /** @return list<int> */
    private function idsDosLancamentos(): array
    {
        return Movement::query()->withTrashed()->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    // ---------------------------------------------------------------------
    // lançamentos
    // ---------------------------------------------------------------------

    public function test_desfazer_um_lancamento_parcelado_lista_as_parcelas_que_serao_apagadas(): void
    {
        $alvo = $this->confirmar($this->propostaDeLancar($this->beatriz, '100', 3));
        [$a, $b, $c] = $this->idsDosLancamentos();
        // O contador de IDs do MySQL não volta atrás entre testes: a largura da coluna varia.
        $largura = max(2, ...array_map(fn (int $id): int => strlen("#{$id}"), [$a, $b, $c]));

        $preview = $this->previewDeDesfazer($alvo);

        $this->assertSame(implode("\n", [
            '↩️ <b>Desfazer a última ação</b>',
            '',
            '<b>Ação:</b> Lançamentos gravados · '.$this->quando($alvo),
            '<b>Fazer:</b> Apagar',
            '<b>Tipo:</b> Lançamento',
            '',
            '<pre>'.str_pad('ID', $largura).'  Resumo',
            str_pad("#{$a}", $largura).'  1/3 · 01/2027 · R$ 100,00',
            str_pad("#{$b}", $largura).'  2/3 · 02/2027 · R$ 100,00',
            str_pad("#{$c}", $largura).'  3/3 · 03/2027 · R$ 100,00</pre>',
            '<b>Total:</b> R$ 300,00 · 3 linhas',
        ]), $preview->text);
        $this->assertTrue($preview->canConfirm);
        $this->assertFalse($preview->truncated);
    }

    public function test_desfazer_um_unico_lancamento_usa_o_singular(): void
    {
        $alvo = $this->confirmar($this->propostaDeLancar($this->beatriz, '10'));

        $texto = $this->previewDeDesfazer($alvo)->text;

        $this->assertStringContainsString('<b>Total:</b> R$ 10,00 · 1 linha', $texto);
        $this->assertStringNotContainsString('1 linhas', $texto);
    }

    public function test_desfazer_um_apagar_mostra_que_as_linhas_voltam(): void
    {
        $this->confirmar($this->propostaDeLancar($this->beatriz, '50', 2));
        $alvo = $this->confirmar(new DeleteMovementsProposal($this->idsDosLancamentos()));

        $texto = $this->previewDeDesfazer($alvo)->text;

        $this->assertStringContainsString('<b>Ação:</b> Lançamentos apagados · '.$this->quando($alvo), $texto);
        $this->assertStringContainsString('<b>Fazer:</b> Restaurar', $texto);
        $this->assertStringContainsString('1/2 · 01/2027 · R$ 50,00', $texto, 'mostra o que será restaurado');
        $this->assertStringContainsString('<b>Total:</b> R$ 100,00 · 2 linhas', $texto);
    }

    public function test_desfazer_uma_alteracao_mostra_o_que_volta(): void
    {
        $this->confirmar($this->propostaDeLancar($this->beatriz, '100'));
        $alvo = $this->confirmar(new UpdateMovementsProposal(
            $this->idsDosLancamentos(),
            MovementPatch::none()->value(Money::of('80'))->description('Mercado <b>'),
        ));
        $id = $this->idsDosLancamentos()[0];

        $texto = $this->previewDeDesfazer($alvo)->text;

        $this->assertStringContainsString('<b>Ação:</b> Lançamentos alterados · '.$this->quando($alvo), $texto);
        $this->assertStringContainsString('<b>Fazer:</b> Voltar', $texto);
        $this->assertStringContainsString('1/1 · 01/2027 · R$ 80,00</pre>', $texto, 'a tabela mostra a linha como está agora');
        $this->assertStringContainsString('<b>Vai voltar:</b>', $texto);
        $this->assertStringContainsString("• #{$id} · Valor R$ 80,00 → R$ 100,00 · Descrição &quot;Mercado &lt;b&gt;&quot; → (vazia)", $texto);
        $this->assertStringNotContainsString('<b>Total:</b>', $texto, 'só há total quando as linhas vão ser apagadas ou restauradas');
    }

    public function test_alteracao_de_muitas_linhas_lista_so_as_primeiras_e_conta_o_resto(): void
    {
        $this->confirmar($this->propostaDeLancar($this->beatriz, '100', 9));
        $alvo = $this->confirmar(new UpdateMovementsProposal($this->idsDosLancamentos(), MovementPatch::none()->value(Money::of('1'))));

        $texto = $this->previewDeDesfazer($alvo)->text;

        $this->assertSame(6, substr_count($texto, '• #'), 'no máximo 6 linhas em "Vai voltar"');
        $this->assertStringContainsString('• … e mais 3', $texto);
    }

    // ---------------------------------------------------------------------
    // recebimentos
    // ---------------------------------------------------------------------

    public function test_desfazer_um_recebimento_registrado(): void
    {
        $alvo = $this->confirmar(new CreateReceiptsProposal($this->recebimento($this->beatriz, '300')));

        $texto = $this->previewDeDesfazer($alvo)->text;

        $this->assertStringContainsString('<b>Ação:</b> Recebimentos registrados · '.$this->quando($alvo), $texto);
        $this->assertStringContainsString('<b>Fazer:</b> Apagar', $texto);
        $this->assertStringContainsString('<b>Tipo:</b> Recebimento', $texto);
        $this->assertStringContainsString('12/2026 · R$ 300,00', $texto);
        $this->assertStringContainsString('<b>Total:</b> R$ 300,00 · 1 linha', $texto);
    }

    public function test_desfazer_uma_alteracao_de_recebimento_mostra_o_valor_que_volta(): void
    {
        $this->confirmar(new CreateReceiptsProposal($this->recebimento($this->beatriz, '300')));
        $id = (int) Receipt::query()->value('id');
        $alvo = $this->confirmar(new UpdateReceiptsProposal([$id], ReceiptPatch::none()->value(Money::of('250'))));

        $texto = $this->previewDeDesfazer($alvo)->text;

        $this->assertStringContainsString('<b>Ação:</b> Recebimentos alterados', $texto);
        $this->assertStringContainsString("• #{$id} · Valor R$ 250,00 → R$ 300,00", $texto);
    }

    // ---------------------------------------------------------------------
    // entidades
    // ---------------------------------------------------------------------

    public function test_desfazer_um_cadastro_arquiva_a_entidade(): void
    {
        $alvo = $this->confirmar(new CreateEntityProposal(NewEntity::category('Farmácia')));
        $id = (int) Category::query()->value('id');

        $preview = $this->previewDeDesfazer($alvo);

        $this->assertSame(implode("\n", [
            '↩️ <b>Desfazer a última ação</b>',
            '',
            '<b>Ação:</b> Cadastro · '.$this->quando($alvo),
            '<b>Fazer:</b> Arquivar',
            '<b>Tipo:</b> Categoria',
            '',
            '<pre>'.str_pad('ID', strlen("#{$id}")).'  Resumo',
            "#{$id}  Farmácia</pre>",
            '<b>Linhas:</b> 1 linha',
        ]), $preview->text);
        $this->assertTrue($preview->canConfirm);
    }

    public function test_desfazer_um_arquivamento_desarquiva(): void
    {
        $categoria = Category::factory()->create(['name' => 'Mercado']);
        $alvo = $this->confirmar(new ArchiveEntityProposal(EntityKind::Category, $categoria->id));

        $texto = $this->previewDeDesfazer($alvo)->text;

        $this->assertStringContainsString('<b>Ação:</b> Arquivamento', $texto);
        $this->assertStringContainsString('<b>Fazer:</b> Desarquivar', $texto);
        $this->assertStringContainsString("#{$categoria->id}  Mercado", $texto);
    }

    public function test_desfazer_uma_renomeacao_mostra_o_nome_atual_e_o_que_volta(): void
    {
        $categoria = Category::factory()->create(['name' => 'Mercado']);
        $alvo = $this->confirmar(new RenameEntityProposal(EntityKind::Category, $categoria->id, 'Supermercado'));

        $texto = $this->previewDeDesfazer($alvo)->text;

        $this->assertStringContainsString('<b>Ação:</b> Renomeação', $texto);
        $this->assertStringContainsString('<b>Fazer:</b> Renomear', $texto);
        $this->assertStringContainsString('Supermercado → Mercado', $texto);
    }

    public function test_nome_de_entidade_com_html_e_escapado(): void
    {
        $alvo = $this->confirmar(new CreateEntityProposal(NewEntity::category('A<b>&B')));

        $texto = $this->previewDeDesfazer($alvo)->text;

        $this->assertStringContainsString('A&lt;b&gt;&amp;B', $texto);
        $this->assertStringNotContainsString('A<b>&B', $texto);
    }

    // ---------------------------------------------------------------------
    // quando não dá
    // ---------------------------------------------------------------------

    public function test_linha_que_mudou_depois_da_acao_bloqueia_a_confirmacao(): void
    {
        $alvo = $this->confirmar($this->propostaDeLancar($this->beatriz, '100'));
        Movement::query()->firstOrFail()->update(['value' => '77.00']);

        $preview = $this->previewDeDesfazer($alvo);

        $this->assertFalse($preview->canConfirm);
        $this->assertStringContainsString('⛔ <b>Não dá para confirmar</b>', $preview->text);
        $this->assertStringContainsString('mudou depois dessa ação', $preview->text);
        $this->assertStringContainsString('<b>Fazer:</b> Apagar', $preview->text, 'continua mostrando o que seria feito');
    }

    public function test_acao_ja_desfeita_vira_so_o_motivo(): void
    {
        $alvo = $this->confirmar($this->propostaDeLancar($this->beatriz, '100'));
        $desfazer = $this->propor(new UndoProposal($alvo->id, $this->autor->id));
        $this->servico->confirm($desfazer->id, $this->autor->telegram_id);

        $preview = $this->previewDeDesfazer($alvo);

        $this->assertFalse($preview->canConfirm);
        $this->assertStringContainsString('Essa ação já foi desfeita.', $preview->text);
        $this->assertStringNotContainsString('<pre>', $preview->text, 'sem tabela quando não há nada a fazer');
        $this->assertStringContainsString('<b>Ação:</b> Lançamentos gravados', $preview->text);
    }

    public function test_acao_que_nao_existe_mostra_o_motivo_sem_o_cabecalho_da_acao(): void
    {
        $proposta = new UndoProposal('00000000-0000-4000-8000-000000000000', $this->autor->id);
        $validacao = $this->app->make(ProposalRunner::class)->validate($proposta);

        $preview = (new PreviewFormatter)->format($proposta, $validacao);

        $this->assertFalse($preview->canConfirm);
        $this->assertStringContainsString('Não encontrei a ação que seria desfeita.', $preview->text);
        $this->assertStringNotContainsString('<b>Ação:</b>', $preview->text);
    }

    public function test_desfazer_um_lote_grande_cabe_no_limite_do_telegram(): void
    {
        $alvo = $this->confirmar($this->propostaDeLancar($this->beatriz, '10', 300));

        $preview = $this->previewDeDesfazer($alvo);

        $this->assertTrue($preview->truncated);
        $this->assertLessThanOrEqual(4096, mb_strlen($preview->text));
        $this->assertStringContainsString('300 linhas', $preview->text);
        $this->assertStringContainsString('linhas omitidas', $preview->text);
        $this->assertTrue($preview->canConfirm);
    }
}
