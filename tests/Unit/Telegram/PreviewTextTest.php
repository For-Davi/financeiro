<?php

namespace Tests\Unit\Telegram;

use App\Telegram\Formatters\PreviewText;
use PHPUnit\Framework\TestCase;

/** As ferramentas de texto do preview (F2-06). Puro: sem banco. */
class PreviewTextTest extends TestCase
{
    public function test_escape_troca_os_caracteres_do_html_do_telegram(): void
    {
        $this->assertSame(
            '&lt;b&gt;Tom &amp; &quot;Jerry&quot; d&#039;água&lt;/b&gt;',
            PreviewText::escape('<b>Tom & "Jerry" d\'água</b>'),
        );
    }

    public function test_escape_nao_mexe_em_texto_comum_nem_em_acento_e_emoji(): void
    {
        $this->assertSame('Pão de açúcar 🧾', PreviewText::escape('Pão de açúcar 🧾'));
    }

    public function test_escape_nao_perde_o_texto_quando_ha_bytes_invalidos(): void
    {
        $this->assertSame("ab\u{FFFD}c", PreviewText::escape("ab\xFFc"));
    }

    public function test_clean_deixa_numa_linha_so(): void
    {
        $this->assertSame('uma duas três', PreviewText::clean("  uma\n\n duas\t\ttrês \r\n"));
    }

    public function test_clean_corta_no_limite_e_termina_em_reticencias(): void
    {
        $this->assertSame('abcd…', PreviewText::clean('abcdefghij', 5));
    }

    public function test_clean_nao_corta_o_que_cabe_exatamente(): void
    {
        $this->assertSame('abcde', PreviewText::clean('abcde', 5));
    }

    public function test_cortar_conta_caracteres_e_nao_bytes(): void
    {
        $this->assertSame('ação…', PreviewText::cut('ação de graças', 5));
        $this->assertSame('ação', PreviewText::cut('ação', 4));
    }

    public function test_html_limpa_e_escapa(): void
    {
        $this->assertSame('a &lt;b&gt; &amp; c', PreviewText::html("a  <b>\n&  c", 80, 120));
    }

    public function test_html_limita_o_tamanho_depois_de_escapado(): void
    {
        $html = PreviewText::html(str_repeat('<', 100), 100, 20);

        $this->assertLessThanOrEqual(20, mb_strlen($html));
        $this->assertSame('&lt;&lt;&lt;&lt;…', $html, 'corta entre caracteres: nunca no meio de uma entidade');
    }

    public function test_html_so_corta_o_que_nao_cabe(): void
    {
        $this->assertSame('&lt;&lt;&lt;&lt;&lt;', PreviewText::html('<<<<<', 80, 20), 'cabe exatamente');
        $this->assertSame('abcd…', PreviewText::html('abcdefghij', 5, 120), 'o limite de caracteres vale antes do escape');
    }

    public function test_html_corta_um_caractere_multibyte_sem_quebrar(): void
    {
        $html = PreviewText::html(str_repeat('ç&', 50), 100, 15);

        $this->assertTrue(mb_check_encoding($html, 'UTF-8'));
        $this->assertLessThanOrEqual(15, mb_strlen($html));
        $this->assertStringEndsWith('…', $html);
        $this->assertDoesNotMatchRegularExpression('/&[a-z#0-9]*$/', substr($html, 0, -strlen('…')), 'não termina numa entidade pela metade');
    }

    public function test_clean_de_texto_so_com_espacos_e_vazio(): void
    {
        $this->assertSame('', PreviewText::clean(" \n\t "));
    }

    public function test_preenchimento_conta_caracteres_e_nao_bytes(): void
    {
        $this->assertSame('ação   ', PreviewText::padRight('ação', 7));
        $this->assertSame('   ação', PreviewText::padLeft('ação', 7));
        $this->assertSame('abcdef', PreviewText::padRight('abcdef', 3), 'não corta');
    }

    public function test_tamanho_conta_unidades_utf16_como_o_telegram(): void
    {
        $this->assertSame(0, PreviewText::length(''));
        $this->assertSame(3, PreviewText::length('abc'));
        $this->assertSame(1, PreviewText::length('ç'));
        $this->assertSame(2, PreviewText::length('🧾'), 'emoji fora do plano básico vale 2');
        $this->assertSame(2, PreviewText::length('⚠️'), 'sinal + seletor de variação');
    }
}
