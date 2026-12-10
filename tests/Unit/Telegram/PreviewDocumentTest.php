<?php

namespace Tests\Unit\Telegram;

use App\Telegram\Formatters\PreviewDocument;
use App\Telegram\Formatters\PreviewText;
use PHPUnit\Framework\TestCase;

/**
 * O encaixe da mensagem no limite de 4096 caracteres e as páginas do "ver todas" (F2-06).
 * Puro: sem banco.
 */
class PreviewDocumentTest extends TestCase
{
    /** @return list<string> linhas de dados "0001 ..." com tamanho fixo */
    private function linhas(int $quantidade, int $tamanho = 40): array
    {
        $linhas = [];

        for ($i = 1; $i <= $quantidade; $i++) {
            $linhas[] = str_pad(sprintf('%04d ', $i), $tamanho, 'x');
        }

        return $linhas;
    }

    /** As linhas de dados que aparecem dentro dos `<pre>` de um texto (sem o cabeçalho e sem avisos). */
    private function dadosEm(string $texto): array
    {
        preg_match_all('/^(\d{4}) x+(?:<\/pre>)?$/m', $texto, $achados);

        return array_map('intval', $achados[1]);
    }

    public function test_sem_tabela_junta_o_cabecalho_e_o_rodape(): void
    {
        $preview = (new PreviewDocument(['<b>Título</b>', ''], '', [], ['Fim']))->build();

        $this->assertSame("<b>Título</b>\n\nFim", $preview->text);
        $this->assertFalse($preview->truncated);
        $this->assertSame([$preview->text], $preview->pages);
    }

    public function test_o_que_cabe_sai_inteiro_dentro_de_um_pre(): void
    {
        $preview = (new PreviewDocument(['Título', ''], 'CAB', ['linha 1', 'linha 2'], ['Total']))->build();

        $this->assertSame("Título\n\n<pre>CAB\nlinha 1\nlinha 2</pre>\nTotal", $preview->text);
        $this->assertFalse($preview->truncated);
        $this->assertSame([$preview->text], $preview->pages);
    }

    public function test_escapa_a_tabela_mas_nao_o_html_das_linhas_de_fora(): void
    {
        $preview = (new PreviewDocument(['<b>Título</b>'], 'A<B', ['x & y <i>'], ['<b>Total</b>']))->build();

        $this->assertStringContainsString('<pre>A&lt;B', $preview->text);
        $this->assertStringContainsString('x &amp; y &lt;i&gt;</pre>', $preview->text);
        $this->assertStringContainsString('<b>Título</b>', $preview->text);
        $this->assertStringContainsString('<b>Total</b>', $preview->text);
    }

    public function test_tabela_grande_fica_no_limite_com_as_primeiras_e_as_ultimas_linhas(): void
    {
        $linhas = $this->linhas(1000);
        $preview = (new PreviewDocument(['Título', ''], 'CAB', $linhas, ['<b>Total:</b> R$ 1,00']))->build();

        $this->assertLessThanOrEqual(PreviewDocument::LIMIT, PreviewText::length($preview->text));
        $this->assertTrue($preview->truncated);

        $mostradas = $this->dadosEm($preview->text);
        $this->assertSame(1, $mostradas[0], 'começa pela primeira linha');
        $this->assertSame(1000, end($mostradas), 'termina na última linha');
        $this->assertContains(2, $mostradas);
        $this->assertContains(999, $mostradas);
        $this->assertNotContains(500, $mostradas, 'o meio fica de fora');

        $omitidas = 1000 - count($mostradas);
        $this->assertStringContainsString("… {$omitidas} linhas omitidas …", $preview->text);
        $this->assertStringEndsWith("</pre>\n<b>Total:</b> R$ 1,00", $preview->text, 'o total continua no fim');
    }

    public function test_mostra_metade_do_comeco_e_metade_do_fim(): void
    {
        $preview = (new PreviewDocument([], 'CAB', $this->linhas(1000), []))->build();
        $mostradas = $this->dadosEm($preview->text);

        $comeco = array_filter($mostradas, fn (int $n): bool => $n <= 500);
        $fim = array_filter($mostradas, fn (int $n): bool => $n > 500);

        $this->assertLessThanOrEqual(1, abs(count($comeco) - count($fim)));
        $this->assertSame(range(1, count($comeco)), array_values($comeco), 'o começo é contínuo');
        $this->assertSame(range(1001 - count($fim), 1000), array_values($fim), 'o fim é contínuo');
    }

    public function test_mostra_a_maior_quantidade_de_linhas_que_cabe(): void
    {
        $preview = (new PreviewDocument(['Título', ''], 'CAB', $this->linhas(1000), ['Total']))->build();

        // Mais uma linha (40 caracteres + quebra) já estouraria o limite.
        $this->assertGreaterThan(PreviewDocument::LIMIT - 60, PreviewText::length($preview->text));
    }

    public function test_uma_linha_omitida_usa_o_singular(): void
    {
        // 41 linhas de 100 caracteres passam do limite por pouco; 40 + o aviso cabem.
        $preview = (new PreviewDocument([], 'C', $this->linhas(41, 100), []))->build();

        $this->assertStringContainsString('… 1 linha omitida …', $preview->text);
        $this->assertCount(40, $this->dadosEm($preview->text));
    }

    public function test_quanto_cabe_nao_trunca(): void
    {
        // 40 linhas de 100 caracteres cabem justas (4052).
        $preview = (new PreviewDocument([], 'C', $this->linhas(40, 100), []))->build();

        $this->assertFalse($preview->truncated);
        $this->assertCount(40, $this->dadosEm($preview->text));
        $this->assertStringNotContainsString('omitida', $preview->text);
    }

    public function test_o_limite_conta_o_emoji_como_duas_unidades(): void
    {
        // 40 linhas de 100 caracteres cabem justas (4052). Com 30 emojis na primeira linha o texto tem
        // 4083 caracteres, menos que o limite, mas 4113 unidades UTF-16: o Telegram recusaria.
        $emojis = str_repeat('🧾', 30);
        $preview = (new PreviewDocument([$emojis], 'C', $this->linhas(40, 100), []))->build();

        $this->assertTrue($preview->truncated);
        $this->assertLessThanOrEqual(PreviewDocument::LIMIT, PreviewText::length($preview->text));
        $this->assertLessThanOrEqual(PreviewDocument::LIMIT, mb_strlen($preview->text));
    }

    public function test_paginas_completas_cada_uma_dentro_do_limite(): void
    {
        $preview = (new PreviewDocument(['Título', ''], 'CAB', $this->linhas(1000), ['<b>Total:</b> R$ 1,00']))->build();

        $this->assertGreaterThan(1, count($preview->pages));

        foreach ($preview->pages as $pagina) {
            $this->assertLessThanOrEqual(PreviewDocument::LIMIT, PreviewText::length($pagina));
            $this->assertSame(substr_count($pagina, '<pre>'), substr_count($pagina, '</pre>'), 'todo <pre> fecha na própria página');
        }
    }

    public function test_paginas_trazem_todas_as_linhas_uma_vez_e_na_ordem(): void
    {
        $preview = (new PreviewDocument(['Título', ''], 'CAB', $this->linhas(1000), ['Total']))->build();

        $todas = [];

        foreach ($preview->pages as $pagina) {
            $todas = [...$todas, ...$this->dadosEm($pagina)];
        }

        $this->assertSame(range(1, 1000), $todas);
    }

    public function test_cada_pagina_com_tabela_repete_o_cabecalho_e_so_a_primeira_tem_o_titulo(): void
    {
        $preview = (new PreviewDocument(['Título', ''], 'CAB', $this->linhas(300), ['Total']))->build();

        $this->assertStringStartsWith('Título', $preview->pages[0]);

        foreach ($preview->pages as $i => $pagina) {
            if ($i > 0) {
                $this->assertStringNotContainsString('Título', $pagina);
            }

            if (str_contains($pagina, '<pre>')) {
                $this->assertStringContainsString("<pre>CAB\n", $pagina);
            }
        }

        $this->assertStringEndsWith('Total', $preview->pages[array_key_last($preview->pages)]);
    }

    public function test_pagina_nunca_termina_com_o_cabecalho_sozinho(): void
    {
        // O título enche quase toda a primeira página: o cabeçalho cabe junto dele, mas cabeçalho + 1ª
        // linha não. O cabeçalho vai para a página seguinte, com a linha.
        $titulo = str_repeat('t', PreviewDocument::LIMIT - 40);
        $preview = (new PreviewDocument([$titulo], 'CAB', $this->linhas(500), []))->build();

        $this->assertSame($titulo, $preview->pages[0]);
        $this->assertStringStartsWith("<pre>CAB\n0001 ", $preview->pages[1]);
    }

    public function test_alertas_escondidos_na_mensagem_aparecem_inteiros_no_ver_todas(): void
    {
        $preview = (new PreviewDocument(
            ['Título', ''],
            'CAB',
            ['linha 1'],
            ['• alerta 1', '• … e mais 1'],
            ['• alerta 1', '• alerta 2'],
        ))->build();

        $this->assertTrue($preview->truncated, 'mesmo com a tabela inteira, escondeu alerta');
        $this->assertStringContainsString('• … e mais 1', $preview->text);
        $this->assertStringNotContainsString('alerta 2', $preview->text);
        $this->assertCount(1, $preview->pages);
        $this->assertStringContainsString('• alerta 2', $preview->pages[0]);
        $this->assertStringNotContainsString('e mais 1', $preview->pages[0]);
    }

    public function test_tabela_vazia_so_com_cabecalho_nao_quebra(): void
    {
        $preview = (new PreviewDocument(['Título'], 'CAB', [], ['Fim']))->build();

        $this->assertSame("Título\n<pre>CAB</pre>\nFim", $preview->text);
        $this->assertFalse($preview->truncated);
    }

    public function test_confirmar_vem_do_chamador(): void
    {
        $this->assertTrue((new PreviewDocument(['x']))->build()->canConfirm);
        $this->assertFalse((new PreviewDocument(['x']))->build(canConfirm: false)->canConfirm);
    }
}
