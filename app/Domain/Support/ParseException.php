<?php

namespace App\Domain\Support;

use InvalidArgumentException;

/**
 * Texto (ou número) que não vira dinheiro, data ou período. A mensagem já está em português e
 * pode ser mostrada ao usuário do bot como está. Ela cita só um trecho curto da entrada
 * ({@see self::excerpt()}), para um texto longo não inundar o chat.
 */
final class ParseException extends InvalidArgumentException
{
    /** Trecho citável da entrada: curto e sem quebras de linha. */
    public static function excerpt(string $input): string
    {
        $oneLine = trim((string) preg_replace('/\s+/u', ' ', $input));

        return mb_strlen($oneLine) > 40 ? mb_substr($oneLine, 0, 40).'…' : $oneLine;
    }
}
