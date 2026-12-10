<?php

namespace Tests\Unit\Telegram;

use App\Telegram\Formatters\PreviewColumn;
use App\Telegram\Formatters\PreviewTable;
use PHPUnit\Framework\TestCase;

/** O alinhamento e o "sobe para o cabeçalho" da tabela do preview (F2-06). Puro: sem banco. */
class PreviewTableTest extends TestCase
{
    /** @return list<PreviewColumn> */
    private function colunas(): array
    {
        return [
            new PreviewColumn('parcela', 'Parc.'),
            new PreviewColumn('periodo', 'Período'),
            new PreviewColumn('valor', 'Valor', right: true),
            new PreviewColumn('devedor', 'Devedor', hoist: true, max: 8),
        ];
    }

    public function test_alinha_as_colunas_e_o_valor_a_direita(): void
    {
        $tabela = PreviewTable::layout($this->colunas(), [
            ['parcela' => '1/3', 'periodo' => '02/2027', 'valor' => 'R$ 100,00', 'devedor' => 'Beatriz'],
            ['parcela' => '10/12', 'periodo' => '11/2027', 'valor' => 'R$ 1.000,00', 'devedor' => 'Beatriz'],
        ]);

        $this->assertSame('Parc.  Período        Valor', $tabela->header);
        $this->assertSame([
            '1/3    02/2027    R$ 100,00',
            '10/12  11/2027  R$ 1.000,00',
        ], $tabela->lines);
    }

    public function test_coluna_igual_em_todas_as_linhas_sobe_para_o_cabecalho(): void
    {
        $tabela = PreviewTable::layout($this->colunas(), [
            ['parcela' => '1/2', 'periodo' => '02/2027', 'valor' => 'R$ 5,00', 'devedor' => 'Beatriz'],
            ['parcela' => '2/2', 'periodo' => '03/2027', 'valor' => 'R$ 5,00', 'devedor' => 'Beatriz'],
        ]);

        $this->assertSame([['key' => 'devedor', 'label' => 'Devedor', 'value' => 'Beatriz']], $tabela->hoisted);
        $this->assertStringNotContainsString('Devedor', $tabela->header);
        $this->assertStringNotContainsString('Beatriz', implode("\n", $tabela->lines));
    }

    public function test_coluna_que_varia_fica_na_tabela(): void
    {
        $tabela = PreviewTable::layout($this->colunas(), [
            ['parcela' => '1/1', 'periodo' => '02/2027', 'valor' => 'R$ 5,00', 'devedor' => 'Beatriz'],
            ['parcela' => '1/1', 'periodo' => '02/2027', 'valor' => 'R$ 5,00', 'devedor' => 'Fulano'],
        ]);

        $this->assertSame([], $tabela->hoisted);
        $this->assertStringContainsString('Devedor', $tabela->header);
        $this->assertStringContainsString('Fulano', $tabela->lines[1]);
    }

    public function test_so_com_uma_linha_tudo_que_pode_subir_sobe(): void
    {
        $tabela = PreviewTable::layout($this->colunas(), [
            ['parcela' => '1/1', 'periodo' => '02/2027', 'valor' => 'R$ 5,00', 'devedor' => 'Beatriz'],
        ]);

        $this->assertCount(1, $tabela->hoisted);
        $this->assertSame('Parc.  Período    Valor', $tabela->header);
        $this->assertSame(['1/1    02/2027  R$ 5,00'], $tabela->lines);
    }

    public function test_nenhum_em_todas_as_linhas_tambem_sobe_com_valor_nulo(): void
    {
        $tabela = PreviewTable::layout($this->colunas(), [
            ['parcela' => '1/2', 'periodo' => '02/2027', 'valor' => 'R$ 5,00', 'devedor' => null],
            ['parcela' => '2/2', 'periodo' => '03/2027', 'valor' => 'R$ 5,00'],
        ]);

        $this->assertSame([['key' => 'devedor', 'label' => 'Devedor', 'value' => null]], $tabela->hoisted);
    }

    public function test_nenhum_numa_linha_so_aparece_como_travessao_na_tabela(): void
    {
        $tabela = PreviewTable::layout($this->colunas(), [
            ['parcela' => '1/2', 'periodo' => '02/2027', 'valor' => 'R$ 5,00', 'devedor' => 'Beatriz'],
            ['parcela' => '2/2', 'periodo' => '03/2027', 'valor' => 'R$ 5,00', 'devedor' => null],
        ]);

        $this->assertSame([], $tabela->hoisted);
        $this->assertSame('2/2    03/2027  R$ 5,00  —', $tabela->lines[1]);
    }

    public function test_coluna_sem_a_marca_de_subir_nunca_sobe(): void
    {
        $tabela = PreviewTable::layout($this->colunas(), [
            ['parcela' => '1/1', 'periodo' => '02/2027', 'valor' => 'R$ 5,00', 'devedor' => 'Beatriz'],
            ['parcela' => '1/1', 'periodo' => '02/2027', 'valor' => 'R$ 5,00', 'devedor' => 'Beatriz'],
        ]);

        $this->assertStringContainsString('Parc.', $tabela->header);
        $this->assertStringContainsString('Período', $tabela->header);
        $this->assertStringContainsString('Valor', $tabela->header);
    }

    public function test_corta_a_celula_no_maximo_da_coluna(): void
    {
        $tabela = PreviewTable::layout($this->colunas(), [
            ['parcela' => '1/1', 'periodo' => '02/2027', 'valor' => 'R$ 5,00', 'devedor' => 'Maximiliano Augusto'],
            ['parcela' => '1/1', 'periodo' => '02/2027', 'valor' => 'R$ 5,00', 'devedor' => 'Fulano'],
        ]);

        $this->assertSame('1/1    02/2027  R$ 5,00  Maximil…', $tabela->lines[0]);
    }

    public function test_o_valor_que_sobe_para_o_cabecalho_nao_e_cortado(): void
    {
        $tabela = PreviewTable::layout($this->colunas(), [
            ['parcela' => '1/2', 'periodo' => '02/2027', 'valor' => 'R$ 5,00', 'devedor' => 'Maximiliano Augusto'],
            ['parcela' => '2/2', 'periodo' => '03/2027', 'valor' => 'R$ 5,00', 'devedor' => 'Maximiliano Augusto'],
        ]);

        $this->assertSame('Maximiliano Augusto', $tabela->hoisted[0]['value']);
    }

    public function test_largura_conta_caracteres_com_acento(): void
    {
        $tabela = PreviewTable::layout([new PreviewColumn('nome', 'Nome'), new PreviewColumn('x', 'X')], [
            ['nome' => 'Açaí', 'x' => '1'],
            ['nome' => 'Bia', 'x' => '2'],
        ]);

        $this->assertSame(['Açaí  1', 'Bia   2'], $tabela->lines);
    }

    public function test_sem_linhas_tem_so_o_cabecalho_e_nada_sobe(): void
    {
        $tabela = PreviewTable::layout($this->colunas(), []);

        $this->assertSame([], $tabela->hoisted);
        $this->assertSame([], $tabela->lines);
        $this->assertSame('Parc.  Período  Valor  Devedor', $tabela->header);
    }

    public function test_linha_sem_a_chave_conta_como_sem_valor(): void
    {
        $tabela = PreviewTable::layout($this->colunas(), [
            ['parcela' => '1/1', 'periodo' => '02/2027'],
        ]);

        $this->assertSame('1/1    02/2027      —', $tabela->lines[0], 'sem dado aparece como travessão, alinhado à direita como o valor');
    }
}
