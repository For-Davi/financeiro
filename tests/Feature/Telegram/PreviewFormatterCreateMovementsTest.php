<?php

namespace Tests\Feature\Telegram;

use App\Domain\Actions\NewMovements;
use App\Domain\Enums\AmountMode;
use App\Domain\Proposals\CreateMovementsProposal;
use App\Domain\Support\Money;
use App\Domain\Support\Period;
use App\Telegram\Formatters\PreviewDocument;
use App\Telegram\Formatters\PreviewFormatter;
use App\Telegram\Formatters\PreviewText;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Telegram\Concerns\BuildsPreviews;
use Tests\TestCase;

/**
 * O preview de "lançar compras" (F2-06): as frases da tabela 8.4 do PROJETO.md viram a tabela certa,
 * com "por parcela" e "total", e o que vem do banco sai escapado.
 */
class PreviewFormatterCreateMovementsTest extends TestCase
{
    use BuildsPreviews;
    use RefreshDatabase;

    public function test_10_reais_a_vista_para_a_beatriz_no_nubank(): void
    {
        $preview = $this->prever(new CreateMovementsProposal(
            $this->compra($this->devedor('Beatriz'), '10', origem: $this->origem('Nubank')),
        ));

        $this->assertSame($this->texto(
            '🧾 <b>Lançar compra</b>',
            '',
            '<b>Devedor:</b> Beatriz',
            '<b>Origem:</b> Nubank',
            '<b>Categoria:</b> —',
            '<b>Compra:</b> 10/12/2026',
            '',
            '<pre>Parc.  Período     Valor',
            '1/1    01/2027  R$ 10,00</pre>',
            '<b>Total:</b> R$ 10,00',
        ), $preview->text);
        $this->assertFalse($preview->truncated);
        $this->assertTrue($preview->canConfirm);
    }

    public function test_300_em_3x_divide_em_tres_de_100_a_partir_de_fevereiro(): void
    {
        $preview = $this->prever(new CreateMovementsProposal(
            $this->compra($this->devedor('Fulano'), '300', 3, AmountMode::Total, $this->origem('Itaú'), periodo: '2027-02'),
        ));

        $this->assertSame($this->texto(
            '🧾 <b>Lançar compra</b>',
            '',
            '<b>Devedor:</b> Fulano',
            '<b>Origem:</b> Itaú',
            '<b>Categoria:</b> —',
            '<b>Compra:</b> 10/12/2026',
            '',
            '<pre>Parc.  Período      Valor',
            '1/3    02/2027  R$ 100,00',
            '2/3    03/2027  R$ 100,00',
            '3/3    04/2027  R$ 100,00</pre>',
            'Por parcela: R$ 100,00 · <b>Total:</b> R$ 300,00',
        ), $preview->text);
    }

    public function test_3x_de_150_na_categoria_mercado_mostra_por_parcela_e_total(): void
    {
        $preview = $this->prever(new CreateMovementsProposal(
            $this->compra($this->devedor('Beatriz'), '150', 3, origem: $this->origem('Nubank'), categoria: $this->categoria('Mercado')),
        ));

        $this->assertStringContainsString('<b>Categoria:</b> Mercado', $preview->text);
        $this->assertStringContainsString("1/3    01/2027  R\$ 150,00\n2/3    02/2027  R\$ 150,00\n3/3    03/2027  R\$ 150,00</pre>", $preview->text);
        $this->assertStringContainsString('Por parcela: R$ 150,00 · <b>Total:</b> R$ 450,00', $preview->text);
    }

    public function test_a_ultima_parcela_absorve_a_diferenca_e_o_preview_mostra(): void
    {
        $preview = $this->prever(new CreateMovementsProposal(
            $this->compra($this->devedor(), '100', 3, AmountMode::Total),
        ));

        $this->assertStringContainsString("1/3    01/2027  R\$ 33,33\n2/3    02/2027  R\$ 33,33\n3/3    03/2027  R\$ 33,34</pre>", $preview->text);
        $this->assertStringContainsString('Por parcela: R$ 33,33 (a última: R$ 33,34) · <b>Total:</b> R$ 100,00', $preview->text);
    }

    public function test_descricao_aparece_no_cabecalho_e_so_quando_existe(): void
    {
        $com = $this->prever(new CreateMovementsProposal($this->compra($this->devedor(), descricao: 'tênis novo')));
        $sem = $this->prever(new CreateMovementsProposal($this->compra($this->devedor('Fulano'))));

        $this->assertStringContainsString("<b>Compra:</b> 10/12/2026\n<b>Descrição:</b> tênis novo\n", $com->text);
        $this->assertStringNotContainsString('Descrição', $sem->text);
    }

    public function test_sem_origem_nem_categoria_mostra_travessao(): void
    {
        $preview = $this->prever(new CreateMovementsProposal($this->compra($this->devedor())));

        $this->assertStringContainsString('<b>Origem:</b> —', $preview->text);
        $this->assertStringContainsString('<b>Categoria:</b> —', $preview->text);
    }

    public function test_varias_compras_numa_tabela_so_com_o_que_muda_em_coluna(): void
    {
        $origem = $this->origem('Nubank');

        $preview = $this->prever(new CreateMovementsProposal(
            $this->compra($this->devedor('Beatriz'), '50', 2, origem: $origem),
            $this->compra($this->devedor('Fulano'), '30', 1, origem: $origem, periodo: '2027-02'),
        ));

        $this->assertSame($this->texto(
            '🧾 <b>Lançar 2 compras</b>',
            '',
            '<b>Origem:</b> Nubank',
            '<b>Categoria:</b> —',
            '<b>Compra:</b> 10/12/2026',
            '',
            '<pre>Parc.  Período     Valor  Devedor',
            '1/2    01/2027  R$ 50,00  Beatriz',
            '2/2    02/2027  R$ 50,00  Beatriz',
            '1/1    02/2027  R$ 30,00  Fulano</pre>',
            '2 compras · 3 parcelas · <b>Total:</b> R$ 130,00',
        ), $preview->text);
    }

    public function test_nome_e_descricao_com_html_saem_escapados(): void
    {
        $preview = $this->prever(new CreateMovementsProposal(
            $this->compra($this->devedor('Tom & <Jerry>'), descricao: '<script>alert("x")</script>', origem: $this->origem('A<B')),
        ));

        $this->assertStringContainsString('<b>Devedor:</b> Tom &amp; &lt;Jerry&gt;', $preview->text);
        $this->assertStringContainsString('<b>Origem:</b> A&lt;B', $preview->text);
        $this->assertStringContainsString('&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt;', $preview->text);
        $this->assertStringNotContainsString('<script>', $preview->text);
    }

    public function test_na_tabela_o_nome_tambem_sai_escapado(): void
    {
        $origem = $this->origem();

        $preview = $this->prever(new CreateMovementsProposal(
            $this->compra($this->devedor('A<b>'), origem: $origem),
            $this->compra($this->devedor('Fulano'), origem: $origem),
        ));

        $this->assertStringContainsString('A&lt;b&gt;', $preview->text);
        $this->assertStringNotContainsString('A<b>', $preview->text);
    }

    public function test_descricao_com_varias_linhas_vira_uma_so_e_a_longa_e_cortada(): void
    {
        $uma = $this->prever(new CreateMovementsProposal($this->compra($this->devedor(), descricao: "linha 1\nlinha 2\r\n\tlinha 3")));
        $longa = $this->prever(new CreateMovementsProposal($this->compra($this->devedor('Fulano'), descricao: str_repeat('a', 300))));

        $this->assertStringContainsString('<b>Descrição:</b> linha 1 linha 2 linha 3', $uma->text);
        $this->assertStringContainsString('<b>Descrição:</b> '.str_repeat('a', PreviewFormatter::VALUE_LENGTH - 1).'…', $longa->text);
    }

    public function test_entidade_arquivada_continua_com_o_nome(): void
    {
        $origem = $this->origem('Nubank');
        $this->arquivar($origem);

        $preview = $this->prever(new CreateMovementsProposal($this->compra($this->devedor(), origem: $origem)));

        $this->assertStringContainsString('<b>Origem:</b> Nubank', $preview->text);
    }

    public function test_id_que_nao_existe_aparece_como_numero_sem_inventar_nome(): void
    {
        $preview = $this->prever(new CreateMovementsProposal(new NewMovements(
            Money::of('10'),
            AmountMode::PerInstallment,
            1,
            Period::of(2027, 1),
            CarbonImmutable::parse('2026-12-10'),
            999999,
            888888,
        )));

        $this->assertStringContainsString('<b>Devedor:</b> #999999', $preview->text);
        $this->assertStringContainsString('<b>Origem:</b> #888888', $preview->text);
    }

    public function test_periodo_que_estoura_o_calendario_nao_quebra_o_preview(): void
    {
        $preview = $this->prever(new CreateMovementsProposal(
            $this->compra($this->devedor(), '10', 3, periodo: '9999-11'),
        ));

        $this->assertStringContainsString("1/3    11/9999  R\$ 10,00\n2/3    12/9999  R\$ 10,00\n3/3    —        R\$ 10,00</pre>", $preview->text);
    }

    public function test_mil_parcelas_cabem_no_limite_e_o_ver_todas_traz_as_mil(): void
    {
        $preview = $this->prever(new CreateMovementsProposal(
            $this->compra($this->devedor(), '100', 1000, origem: $this->origem()),
        ));

        $this->assertTrue($preview->truncated);
        $this->assertLessThanOrEqual(PreviewDocument::LIMIT, PreviewText::length($preview->text));
        $this->assertStringContainsString('1/1000', $preview->text);
        $this->assertStringContainsString('1000/1000', $preview->text);
        $this->assertMatchesRegularExpression('/… \d+ linhas omitidas …/', $preview->text);
        $this->assertStringContainsString('<b>Total:</b> R$ 100.000,00', $preview->text);

        $linhas = 0;

        foreach ($preview->pages as $pagina) {
            $this->assertLessThanOrEqual(PreviewDocument::LIMIT, PreviewText::length($pagina));
            $linhas += preg_match_all('/^\d+\/1000 /m', $pagina);
        }

        $this->assertSame(1000, $linhas, 'o "ver todas" mostra as mil parcelas, uma vez cada');
        $this->assertStringContainsString('<b>Total:</b> R$ 100.000,00', $preview->pages[array_key_last($preview->pages)]);
    }
}
