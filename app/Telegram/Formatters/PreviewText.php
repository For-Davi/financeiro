<?php

namespace App\Telegram\Formatters;

/**
 * Pequenas ferramentas de texto do preview: escape para o `parse_mode` HTML do Telegram, limpeza dos
 * valores que vêm do banco, preenchimento das colunas e a contagem de tamanho que o Telegram aplica.
 *
 * Tudo que o usuário ou o banco escreveu (nome, descrição) passa por {@see self::escape()} antes de
 * entrar numa mensagem (PROJETO.md, seção 9, "HTML do Telegram").
 */
final class PreviewText
{
    private function __construct() {}

    /** Troca `<`, `>`, `&` e aspas pelas entidades que o `parse_mode` HTML do Telegram entende. */
    public static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Deixa o texto numa linha só (espaços e quebras viram um espaço) e, se passar de `$max`
     * caracteres, corta e termina com "…". A descrição de um lançamento é `text` no banco e pode ter
     * várias linhas, o que quebraria a tabela.
     */
    public static function clean(string $text, int $max = 120): string
    {
        $flat = trim((string) preg_replace('/\s+/u', ' ', mb_scrub($text)));

        return self::cut($flat, $max);
    }

    /**
     * O texto pronto para entrar numa linha HTML: limpo ({@see self::clean()}), escapado e com **no
     * máximo `$maxHtml` caracteres depois de escapado**. O escape engorda o texto (`<` vira `&lt;`),
     * então só limitar antes não basta para a mensagem caber no Telegram. Quando precisa cortar,
     * corta entre dois caracteres e termina em "…", nunca no meio de uma entidade.
     */
    public static function html(string $text, int $max, int $maxHtml): string
    {
        $clean = self::clean($text, $max);
        $html = self::escape($clean);

        if (mb_strlen($html) <= $maxHtml) {
            return $html;
        }

        $out = '';

        foreach (mb_str_split($clean) as $char) {
            $piece = self::escape($char);

            if (mb_strlen($out) + mb_strlen($piece) > $maxHtml - 1) {
                break;
            }

            $out .= $piece;
        }

        return $out.'…';
    }

    /** Corta em `$max` caracteres (contando o "…" que fica no fim). */
    public static function cut(string $text, int $max): string
    {
        return mb_strlen($text) > $max ? mb_substr($text, 0, max(0, $max - 1)).'…' : $text;
    }

    public static function padRight(string $text, int $width): string
    {
        return $text.str_repeat(' ', max(0, $width - mb_strlen($text)));
    }

    public static function padLeft(string $text, int $width): string
    {
        return str_repeat(' ', max(0, $width - mb_strlen($text))).$text;
    }

    /**
     * O tamanho da mensagem como o Telegram conta: unidades UTF-16, em que um emoji vale 2. Aqui
     * conta o HTML inteiro, com tags e entidades, que o Telegram desconta: só sobra margem.
     */
    public static function length(string $text): int
    {
        return intdiv(strlen((string) mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }
}
