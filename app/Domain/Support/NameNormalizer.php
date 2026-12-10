<?php

namespace App\Domain\Support;

use Illuminate\Support\Str;

/**
 * Nome digitado ou cadastrado → forma de comparação: minúsculas, sem acento nem pontuação e com
 * espaços simples. É o que faz "JOSÉ", "José" e "jose" serem o mesmo nome e "Itaú-PJ" virar
 * "itau pj". Só serve para comparar: nunca é o que se mostra ao usuário nem o que se grava.
 *
 * O banco já ignora acento e caixa na igualdade (collation `utf8mb4_0900_ai_ci`), mas aliases são
 * JSON e a aproximação (erro de digitação) não existe no MySQL: por isso o `NameResolver` compara
 * em PHP, e precisa desta forma única.
 */
final class NameNormalizer
{
    /** `  JOSÉ  d'Ávila-Souza ` → `jose davila souza` */
    public static function normalize(string $text): string
    {
        // Espaço (inclusive o não separável, tab e quebra de linha) vira espaço comum antes de
        // transliterar; o apóstrofo, reto ou tipográfico, some: "D'Ávila" é "davila", não "d avila".
        $text = (string) preg_replace('/\s+/u', ' ', $text);
        $text = str_replace(["'", '’', '‘', '`', '´'], '', $text);

        $text = strtolower(Str::ascii($text));

        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $text));
    }

    /**
     * As palavras de {@see self::normalize()}; vazio se não sobrar nada.
     *
     * @return list<string>
     */
    public static function words(string $text): array
    {
        $normalized = self::normalize($text);

        return $normalized === '' ? [] : explode(' ', $normalized);
    }
}
