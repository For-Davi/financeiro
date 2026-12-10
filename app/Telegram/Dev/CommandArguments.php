<?php

namespace App\Telegram\Dev;

/**
 * O texto depois do comando → lista de argumentos. Separa por espaço; um nome com espaço vai entre
 * aspas (`"ana paula"`). As aspas "bonitas" (`“ ”`) que o teclado do celular costuma trocar também valem.
 *
 *   `10 beatriz nubank 2027-01`   → ['10', 'beatriz', 'nubank', '2027-01']
 *   `10 "ana paula" nubank 2027-01 3x` → ['10', 'ana paula', 'nubank', '2027-01', '3x']
 *
 * Só parte o texto: o que cada argumento significa é do {@see DevProposalBuilder}.
 */
final class CommandArguments
{
    /**
     * @return list<string>
     *
     * @throws DevCommandException aspas abertas e não fechadas
     */
    public static function split(?string $text): array
    {
        $text = strtr(trim((string) $text), ['“' => '"', '”' => '"']);

        if ($text === '') {
            return [];
        }

        if (substr_count($text, '"') % 2 !== 0) {
            throw new DevCommandException('Faltou fechar as aspas.');
        }

        preg_match_all('/"([^"]*)"|(\S+)/u', $text, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);

        $arguments = [];

        foreach ($matches as $match) {
            $arguments[] = trim($match[1] ?? $match[2] ?? '');
        }

        return $arguments;
    }
}
