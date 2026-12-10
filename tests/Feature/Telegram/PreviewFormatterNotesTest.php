<?php

namespace Tests\Feature\Telegram;

use App\Domain\Actions\MovementPatch;
use App\Domain\Enums\AmountMode;
use App\Domain\Enums\IssueCode;
use App\Domain\Proposals\CreateMovementsProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\UpdateMovementsProposal;
use App\Domain\Services\PendingActionService;
use App\Domain\Services\ProposalIssue;
use App\Domain\Services\ValidationResult;
use App\Domain\Support\Money;
use App\Domain\Support\Period;
use App\Models\Movement;
use App\Models\PendingAction;
use App\Models\TelegramUser;
use App\Telegram\Formatters\PreviewDocument;
use App\Telegram\Formatters\PreviewFormatter;
use App\Telegram\Formatters\PreviewText;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Domain\Concerns\FixesProposalRules;
use Tests\Feature\Telegram\Concerns\BuildsPreviews;
use Tests\TestCase;

/**
 * Erros e alertas no preview, o limite de 4096 caracteres e a ligação com o `PendingActionService`
 * (F2-06): os alertas vêm de `revalidate()` e o preview do payload gravado é o da proposta original.
 */
class PreviewFormatterNotesTest extends TestCase
{
    use BuildsPreviews;
    use FixesProposalRules;
    use RefreshDatabase;

    private function proposta(): CreateMovementsProposal
    {
        return new CreateMovementsProposal($this->compra($this->devedor('Beatriz')));
    }

    private function alerta(string $mensagem = 'O valor é alto.', ?int $item = null): ProposalIssue
    {
        return new ProposalIssue(IssueCode::HighValue, $mensagem, $item);
    }

    private function erro(string $mensagem = 'O valor é pequeno demais.', ?int $item = null): ProposalIssue
    {
        return new ProposalIssue(IssueCode::ValueTooSmall, $mensagem, $item);
    }

    /** @return list<ProposalIssue> */
    private function alertas(int $quantidade): array
    {
        return array_map(fn (int $i): ProposalIssue => $this->alerta("Alerta número {$i}."), range(1, $quantidade));
    }

    // ------------------------------------------------------------ alertas e erros

    public function test_alerta_aparece_depois_do_resumo(): void
    {
        $preview = $this->prever($this->proposta(), ValidationResult::of([$this->alerta()]));

        $this->assertStringEndsWith("<b>Total:</b> R\$ 10,00\n\n⚠️ <b>Atenção</b>\n• O valor é alto.", $preview->text);
        $this->assertTrue($preview->canConfirm, 'alerta não bloqueia');
        $this->assertFalse($preview->truncated);
    }

    public function test_sem_problemas_nao_tem_secao_de_alerta(): void
    {
        $texto = $this->prever($this->proposta())->text;

        $this->assertStringNotContainsString('Atenção', $texto);
        $this->assertStringNotContainsString('Não dá para confirmar', $texto);
    }

    public function test_erro_aparece_e_tira_o_confirmar(): void
    {
        $preview = $this->prever($this->proposta(), ValidationResult::of([$this->erro('A origem foi arquivada.')]));

        $this->assertStringEndsWith("\n\n⛔ <b>Não dá para confirmar</b>\n• A origem foi arquivada.", $preview->text);
        $this->assertFalse($preview->canConfirm);
    }

    public function test_erros_vem_antes_dos_alertas_cada_um_na_sua_secao(): void
    {
        $preview = $this->prever($this->proposta(), ValidationResult::of([$this->alerta('Alerta A.'), $this->erro('Erro B.')]));

        $this->assertStringEndsWith(
            "\n\n⛔ <b>Não dá para confirmar</b>\n• Erro B.\n\n⚠️ <b>Atenção</b>\n• Alerta A.",
            $preview->text,
        );
    }

    public function test_item_da_proposta_vira_prefixo_da_mensagem(): void
    {
        $preview = $this->prever($this->proposta(), ValidationResult::of([$this->alerta('Valor alto.', 2)]));

        $this->assertStringContainsString('• Item 2: Valor alto.', $preview->text);
    }

    public function test_mensagem_de_alerta_sai_escapada(): void
    {
        $preview = $this->prever($this->proposta(), ValidationResult::of([$this->alerta('Cuidado com <b>isso</b> & aquilo')]));

        $this->assertStringContainsString('• Cuidado com &lt;b&gt;isso&lt;/b&gt; &amp; aquilo', $preview->text);
    }

    public function test_mensagem_muito_longa_e_cortada(): void
    {
        $preview = $this->prever($this->proposta(), ValidationResult::of([$this->alerta(str_repeat('a', 500))]));

        $this->assertStringContainsString('• '.str_repeat('a', 159).'…', $preview->text);
    }

    public function test_seis_alertas_cabem_todos(): void
    {
        $preview = $this->prever($this->proposta(), ValidationResult::of($this->alertas(6)));

        $this->assertSame(6, substr_count($preview->text, '• Alerta número'));
        $this->assertStringNotContainsString('e mais', $preview->text);
        $this->assertFalse($preview->truncated);
    }

    public function test_mais_de_seis_alertas_a_mensagem_mostra_seis_e_o_ver_todas_mostra_todos(): void
    {
        $preview = $this->prever($this->proposta(), ValidationResult::of($this->alertas(9)));

        $this->assertSame(6, substr_count($preview->text, '• Alerta número'));
        $this->assertStringContainsString('• … e mais 3 (toque em 🔎 para ver tudo)', $preview->text);
        $this->assertTrue($preview->truncated);
        $this->assertTrue($preview->canConfirm);

        $this->assertCount(1, $preview->pages);
        $this->assertSame(9, substr_count($preview->pages[0], '• Alerta número'));
        $this->assertStringContainsString('• Alerta número 9.', $preview->pages[0]);
        $this->assertStringNotContainsString('e mais', $preview->pages[0]);
    }

    public function test_o_limite_de_seis_e_dividido_entre_erros_e_alertas(): void
    {
        $erros = array_map(fn (int $i): ProposalIssue => $this->erro("Erro número {$i}."), range(1, 4));
        $preview = $this->prever($this->proposta(), ValidationResult::of([...$erros, ...$this->alertas(5)]));

        $this->assertSame(4, substr_count($preview->text, '• Erro número'));
        $this->assertSame(2, substr_count($preview->text, '• Alerta número'));
        $this->assertStringContainsString('• … e mais 3 (toque em 🔎 para ver tudo)', $preview->text);
        $this->assertFalse($preview->canConfirm);
        $this->assertSame(5, substr_count($preview->pages[0], '• Alerta número'));
    }

    public function test_so_erros_acima_do_limite_nao_deixa_uma_secao_de_alerta_vazia(): void
    {
        $erros = array_map(fn (int $i): ProposalIssue => $this->erro("Erro número {$i}."), range(1, 6));
        $preview = $this->prever($this->proposta(), ValidationResult::of([...$erros, ...$this->alertas(2)]));

        $this->assertStringNotContainsString('⚠️ <b>Atenção</b>'."\n• …", $preview->text);
        $this->assertStringNotContainsString("<b>Atenção</b>\n\n", $preview->text);
        $this->assertStringContainsString('• … e mais 2', $preview->text);
        $this->assertStringContainsString('⚠️ <b>Atenção</b>', $preview->pages[0]);
    }

    // ----------------------------------------------------------- erros do pedido

    public function test_a_mensagem_de_erro_do_pedido_lista_so_os_erros(): void
    {
        $texto = (new PreviewFormatter)->errors(ValidationResult::of([
            $this->erro('Primeiro erro.'),
            $this->alerta('Isto é só alerta.'),
            $this->erro('Segundo <erro>.', 2),
        ]));

        $this->assertSame($this->texto(
            '⛔ <b>Não consegui preparar esse pedido</b>',
            '',
            '• Primeiro erro.',
            '• Item 2: Segundo &lt;erro&gt;.',
        ), $texto);
    }

    public function test_a_mensagem_de_erro_do_pedido_tambem_tem_limite(): void
    {
        $erros = array_map(fn (int $i): ProposalIssue => $this->erro("Erro número {$i}."), range(1, 9));

        $texto = (new PreviewFormatter)->errors(ValidationResult::of($erros));

        $this->assertSame(6, substr_count($texto, '• Erro número'));
        $this->assertStringEndsWith('• … e mais 3', $texto);
    }

    // -------------------------------------------------------------------- limite

    /** Um nome do tamanho máximo da coluna (120) feito do que mais engorda no escape: 96 caracteres que viram ~500. */
    private function nomeQueEngordaNoEscape(): string
    {
        return str_repeat('<b>&"\'', 16);
    }

    /** O mesmo, para descrição e mensagens, que não têm limite no banco: 600 caracteres. */
    private function textoQueEngordaNoEscape(): string
    {
        return str_repeat('<b>&"\'', 100);
    }

    public function test_o_pior_caso_de_lancar_cabe_no_limite_e_nas_paginas(): void
    {
        $nome = $this->nomeQueEngordaNoEscape();
        $perigoso = $this->textoQueEngordaNoEscape();
        $erros = array_map(fn (int $i): ProposalIssue => $this->erro($perigoso, $i), range(1, 9));

        $preview = $this->prever(
            new CreateMovementsProposal($this->compra(
                $this->devedor($nome),
                '100',
                1000,
                origem: $this->origem($nome),
                categoria: $this->categoria($nome),
                descricao: $perigoso,
            )),
            ValidationResult::of([...$erros, ...$this->alertas(30)]),
        );

        $this->assertTrue($preview->truncated);
        $this->assertLessThanOrEqual(PreviewDocument::LIMIT, PreviewText::length($preview->text));
        $this->assertStringContainsString('linhas omitidas', $preview->text, 'mesmo no pior caso a tabela não some');

        foreach ($preview->pages as $pagina) {
            $this->assertLessThanOrEqual(PreviewDocument::LIMIT, PreviewText::length($pagina));
        }
    }

    public function test_o_pior_caso_de_alterar_com_todos_os_campos_cabe_no_limite(): void
    {
        $nome = $this->nomeQueEngordaNoEscape();
        $perigoso = $this->textoQueEngordaNoEscape();
        $linhas = Movement::factory()->for($this->devedor($nome))->installments(3, '2027-01')
            ->create(['value' => '100.00', 'date_buy' => '2026-12-10', 'description' => $perigoso]);

        $patch = MovementPatch::none()
            ->value(Money::of('120'))
            ->dateBuy(CarbonImmutable::parse('2026-12-11'))
            ->period(Period::of(2027, 5))
            ->member($this->devedor($nome.'2')->id)
            ->origin($this->origem($nome)->id)
            ->category($this->categoria($nome)->id)
            ->description($perigoso);
        $erros = array_map(fn (int $i): ProposalIssue => $this->erro($perigoso, $i), range(1, 9));

        $preview = $this->prever(
            new UpdateMovementsProposal($linhas->pluck('id')->all(), $patch),
            ValidationResult::of([...$erros, ...$this->alertas(30)]),
        );

        $this->assertLessThanOrEqual(PreviewDocument::LIMIT, PreviewText::length($preview->text));
        $this->assertStringContainsString('1/3', $preview->text, 'as linhas da tabela continuam aparecendo');

        foreach ($preview->pages as $pagina) {
            $this->assertLessThanOrEqual(PreviewDocument::LIMIT, PreviewText::length($pagina));
        }
    }

    // ------------------------------------------------- ligação com o serviço da F2-05

    private function proporComoAdmin(Proposal $proposta): PendingAction
    {
        $autor = TelegramUser::factory()->admin()->create();
        config(['financeiro.telegram.admin_ids' => [$autor->telegram_id], 'financeiro.telegram.allowed_ids' => []]);

        $resultado = $this->app->make(PendingActionService::class)->propose($autor, $autor->telegram_id, $proposta);
        $this->assertTrue($resultado->accepted(), implode(' | ', $resultado->validation->errorMessages()));

        return $resultado->pending;
    }

    public function test_os_alertas_do_preview_vem_do_revalidate_do_servico(): void
    {
        $this->fixarHojeELimites();

        // Compra daqui a um ano: o validador alerta (mais de 7 dias à frente), mas deixa propor.
        $proposta = new CreateMovementsProposal($this->compra($this->devedor('Beatriz'), data: '2027-12-10'));
        $pendencia = $this->proporComoAdmin($proposta);

        $validacao = $this->app->make(PendingActionService::class)->revalidate($pendencia);
        $preview = $this->prever($pendencia->proposal(), $validacao);

        $this->assertTrue($validacao->hasWarnings());
        $this->assertStringContainsString('⚠️ <b>Atenção</b>', $preview->text);
        $this->assertStringContainsString('• '.PreviewText::escape($validacao->warningMessages()[0]), $preview->text);
        $this->assertTrue($preview->canConfirm);
    }

    public function test_o_preview_do_payload_gravado_e_o_da_proposta_original(): void
    {
        $this->fixarHojeELimites();

        $devedor = $this->devedor('Beatriz');
        $original = new CreateMovementsProposal(
            $this->compra($devedor, '300', 3, AmountMode::Total, $this->origem('Nubank'), $this->categoria('Mercado'), 'tênis novo'),
            $this->compra($this->devedor('Fulano'), '45.50', descricao: 'pão & café'),
        );
        $pendencia = $this->proporComoAdmin($original);

        $this->assertSame($this->prever($original)->text, $this->prever(PendingAction::query()->findOrFail($pendencia->id)->proposal())->text);
    }

    public function test_o_preview_de_alterar_le_as_linhas_do_banco_e_mostra_o_total_novo(): void
    {
        $this->fixarHojeELimites();

        $linhas = Movement::factory()->for($this->devedor('Beatriz'))->installments(2, '2027-01')
            ->create(['value' => '100.00', 'date_buy' => '2026-12-10']);
        $proposta = new UpdateMovementsProposal($linhas->pluck('id')->all(), MovementPatch::none()->value(Money::of('110')));
        $pendencia = $this->proporComoAdmin($proposta);

        $preview = $this->prever($pendencia->proposal(), $this->app->make(PendingActionService::class)->revalidate($pendencia));

        $this->assertStringContainsString('<b>Total:</b> R$ 200,00 → R$ 220,00', $preview->text);
        $this->assertStringContainsString('• Valor por parcela → R$ 110,00', $preview->text);
    }
}
