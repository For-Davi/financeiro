<?php

namespace Tests\Unit\Telegram;

use App\Telegram\Formatters\AgentReply;
use App\Telegram\Formatters\PreviewText;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A resposta de texto do agente (F3-06): o Markdown que o modelo costuma escorregar para dentro some, e o texto
 * cabe nas mensagens do Telegram. Sem banco e sem Telegram. Só nomes fictícios.
 */
class AgentReplyTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string}> */
    public static function textos(): array
    {
        return [
            'texto puro não muda' => ['Beatriz deve R$ 10,00 em janeiro.', 'Beatriz deve R$ 10,00 em janeiro.'],
            'negrito com asteriscos' => ['A Beatriz deve **R$ 100,00** hoje.', 'A Beatriz deve R$ 100,00 hoje.'],
            'negrito com sublinhados' => ['Total: __R$ 5,00__.', 'Total: R$ 5,00.'],
            'itálico com asterisco' => ['Isto é *importante* mesmo.', 'Isto é importante mesmo.'],
            'código em linha' => ['Use `propose_movements` aqui.', 'Use propose_movements aqui.'],
            'cerca de código sem a cerca' => ["Veja:\n```\nlinha 1\nlinha 2\n```\nFim.", "Veja:\nlinha 1\nlinha 2\nFim."],
            'cerca com linguagem' => ["```json\n{\"a\": 1}\n```", '{"a": 1}'],
            'títulos viram texto' => ["## Saldo\n### Por mês\nOk", "Saldo\nPor mês\nOk"],
            'marcadores com asterisco viram hífen' => ["* Nubank: R$ 10,00\n* Inter: R$ 5,00", "- Nubank: R$ 10,00\n- Inter: R$ 5,00"],
            'marcador com hífen fica' => ["- Nubank: R$ 10,00\n- Inter: R$ 5,00", "- Nubank: R$ 10,00\n- Inter: R$ 5,00"],
            'marcador com bolinha vira hífen' => ["• um\n• dois", "- um\n- dois"],
            'link vira texto e endereço' => ['Veja [o site](https://exemplo.com/a) agora.', 'Veja o site (https://exemplo.com/a) agora.'],
            'multiplicação com asterisco solto não é itálico' => ['Calcule 5 * 3 * 2 e some.', 'Calcule 5 * 3 * 2 e some.'],
            'snake_case não é itálico' => ['A tool find_entities e a get_balance respondem.', 'A tool find_entities e a get_balance respondem.'],
            'negrito e itálico juntos' => ['Está ***pago***.', 'Está pago.'],
            'três linhas em branco viram uma' => ["a\n\n\n\nb", "a\n\nb"],
            'espaço no fim da linha some' => ["a   \nb", "a\nb"],
            'quebra de linha do Windows' => ["a\r\nb", "a\nb"],
            'acentos e emoji ficam' => ['Maçã 🍎 — não é **ação**.', 'Maçã 🍎 — não é ação.'],
            'só espaços' => ["  \n  ", ''],
            'vazio' => ['', ''],
        ];
    }

    #[DataProvider('textos')]
    public function test_limpa_o_markdown(string $entrada, string $esperado): void
    {
        $this->assertSame($esperado, AgentReply::clean($entrada));
    }

    public function test_texto_curto_e_uma_mensagem_so(): void
    {
        $this->assertSame(['Oi, tudo bem?'], AgentReply::pages('Oi, tudo bem?'));
    }

    public function test_sem_texto_nao_ha_mensagem(): void
    {
        $this->assertSame([], AgentReply::pages(''));
        $this->assertSame([], AgentReply::pages("  \n \n"));
    }

    public function test_texto_grande_e_dividido_entre_linhas_e_nada_se_perde(): void
    {
        $linhas = [];

        for ($i = 1; $i <= 400; $i++) {
            $linhas[] = sprintf('Linha %03d: Beatriz deve R$ %d,00 em janeiro de 2027.', $i, $i);
        }

        $texto = implode("\n", $linhas);
        $paginas = AgentReply::pages($texto);

        $this->assertGreaterThan(1, count($paginas));

        foreach ($paginas as $pagina) {
            $this->assertLessThanOrEqual(AgentReply::LIMIT, PreviewText::length($pagina));
            $this->assertLessThanOrEqual(4096, PreviewText::length($pagina), 'passa do limite do Telegram');
            $this->assertSame($pagina, trim($pagina));
        }

        // Cortou entre linhas e na ordem: juntando as páginas volta o texto inteiro.
        $this->assertSame($texto, implode("\n", $paginas));
    }

    public function test_uma_linha_maior_que_o_limite_e_cortada_sem_perder_nada(): void
    {
        $linha = str_repeat('ação ', 2000); // 10.000 caracteres sem quebra de linha
        $paginas = AgentReply::pages(trim($linha));

        $this->assertGreaterThan(2, count($paginas));

        foreach ($paginas as $pagina) {
            $this->assertLessThanOrEqual(4096, PreviewText::length($pagina));
        }

        $this->assertSame(mb_strlen(str_replace(' ', '', $linha)), mb_strlen(str_replace(' ', '', implode('', $paginas))));
    }

    public function test_emoji_conta_dois_no_limite_do_telegram(): void
    {
        // 2.500 emojis = 5.000 unidades UTF-16: não cabem em uma mensagem, embora tenham só 2.500 caracteres.
        $paginas = AgentReply::pages(str_repeat('😀', 2500));

        $this->assertGreaterThan(1, count($paginas));

        foreach ($paginas as $pagina) {
            $this->assertLessThanOrEqual(4096, PreviewText::length($pagina));
        }
    }

    public function test_bytes_invalidos_nao_quebram_a_limpeza(): void
    {
        $limpo = AgentReply::clean("a\xC3\x28b **c**");

        $this->assertTrue(mb_check_encoding($limpo, 'UTF-8'), 'o texto limpo tem que ser UTF-8 válido para o Telegram aceitar');
        $this->assertStringEndsWith('c', $limpo);
    }
}
