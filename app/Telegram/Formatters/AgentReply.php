<?php

namespace App\Telegram\Formatters;

/**
 * A resposta de **texto** do agente, pronta para o Telegram: sem Markdown e em mensagens que cabem no limite.
 *
 * O prompt manda responder em texto puro, mas o Haiku escorrega: ele imita o formato do próprio prompt e já
 * respondeu `**R$ 100,00**` (achado da F3-02). Por isso a resposta é **limpa aqui**, em vez de confiar só no
 * prompt, e vai **sem `parse_mode`**: o que sobrar de `*`, `_` ou `<` aparece como texto, nunca quebra o envio.
 * O preview de uma proposta não passa por aqui (é gerado pelo PHP, em HTML, por {@see PreviewFormatter}).
 */
final class AgentReply
{
    /** Tamanho máximo de cada mensagem (o limite do Telegram é 4096 unidades UTF-16; sobra margem). */
    public const LIMIT = 4000;

    private function __construct() {}

    /** Tira a marcação de Markdown que o modelo costuma usar e deixa só o texto. */
    public static function clean(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", mb_scrub($text));

        // Cercas de bloco de código (```), com ou sem linguagem: some a linha da cerca, fica o conteúdo.
        $text = (string) preg_replace('/^[ \t]*```[^\n]*\n?/m', '', $text);

        // Títulos: "## Saldo" -> "Saldo".
        $text = (string) preg_replace('/^[ \t]{0,3}#{1,6}[ \t]+/m', '', $text);

        // Marcadores com asterisco ou bolinha viram hífen (o hífen já é texto puro).
        $text = (string) preg_replace('/^([ \t]*)[*•][ \t]+/mu', '$1- ', $text);

        // Link: "[texto](https://…)" -> "texto (https://…)".
        $text = (string) preg_replace('/\[([^\]\n]+)\]\((https?:\/\/[^)\s]+)\)/', '$1 ($2)', $text);

        // Negrito (**x**, __x__), itálico (*x*) e código (`x`): fica o miolo. O itálico só vale colado ao texto
        // ("5 * 3 * 2" não é itálico) e fora de palavra ("snake_case" fica como está).
        $text = (string) preg_replace('/\*\*(?=\S)([^\n]+?)(?<=\S)\*\*/u', '$1', $text);
        $text = (string) preg_replace('/(?<![\w])__(?=\S)([^\n]+?)(?<=\S)__(?![\w])/u', '$1', $text);
        $text = (string) preg_replace('/(?<![\w*])\*(?=\S)([^*\n]+?)(?<=\S)\*(?![\w*])/u', '$1', $text);
        $text = (string) preg_replace('/`([^`\n]+)`/u', '$1', $text);

        // No máximo uma linha em branco seguida, sem espaço sobrando nas pontas.
        $text = (string) preg_replace('/[ \t]+\n/', "\n", $text);
        $text = (string) preg_replace('/\n{3,}/', "\n\n", $text);

        return trim($text);
    }

    /**
     * Divide o texto em mensagens de até {@see self::LIMIT} caracteres, de preferência entre parágrafos e
     * depois entre linhas; uma linha maior que o limite é cortada no limite.
     *
     * @return list<string> vazia se não há texto
     */
    public static function pages(string $text): array
    {
        $text = trim($text);

        if ($text === '') {
            return [];
        }

        $pages = [];
        $current = '';

        foreach (explode("\n", $text) as $line) {
            foreach (self::fit($line) as $piece) {
                $joined = $current === '' ? $piece : $current."\n".$piece;

                if ($current !== '' && PreviewText::length($joined) > self::LIMIT) {
                    $pages[] = trim($current);
                    $current = $piece;

                    continue;
                }

                $current = $joined;
            }
        }

        if (trim($current) !== '') {
            $pages[] = trim($current);
        }

        return $pages;
    }

    /**
     * Uma linha, ou os pedaços dela quando passa do limite sozinha.
     *
     * @return list<string>
     */
    private static function fit(string $line): array
    {
        if (PreviewText::length($line) <= self::LIMIT) {
            return [$line];
        }

        $pieces = [];
        $piece = '';

        foreach (mb_str_split($line) as $char) {
            if (PreviewText::length($piece.$char) > self::LIMIT) {
                $pieces[] = $piece;
                $piece = '';
            }

            $piece .= $char;
        }

        if ($piece !== '') {
            $pieces[] = $piece;
        }

        return $pieces;
    }
}
