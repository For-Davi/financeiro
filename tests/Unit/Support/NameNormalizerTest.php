<?php

namespace Tests\Unit\Support;

use App\Domain\Support\NameNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Forma de comparação de nomes (F2-02). Pura: sem banco nem aplicação. Só nomes fictícios. */
class NameNormalizerTest extends TestCase
{
    /** @return array<string, array{string, string}> entrada → normalizado */
    public static function normalizados(): array
    {
        return [
            'já normalizado' => ['beatriz', 'beatriz'],
            'caixa alta' => ['BEATRIZ', 'beatriz'],
            'caixa mista' => ['BeAtRiZ', 'beatriz'],
            'acento agudo' => ['José', 'jose'],
            'til e cedilha' => ['João Conceição', 'joao conceicao'],
            'acento e caixa juntos' => ['ITAÚ', 'itau'],
            'cartão com cedilha e acento' => ['Cartão Açaí', 'cartao acai'],
            'trema e ene' => ['Ünïcode ñ', 'unicode n'],
            'espaços repetidos e nas pontas' => ['  Maria   da  Silva ', 'maria da silva'],
            'espaço não separável (NBSP)' => ["Maria\u{00A0}Silva", 'maria silva'],
            'tab e quebra de linha' => ["Maria\tSilva\nSouza", 'maria silva souza'],
            'apóstrofo reto some' => ["D'Ávila", 'davila'],
            'apóstrofo tipográfico some' => ['D’Ávila', 'davila'],
            'hífen vira espaço' => ['Itaú-PJ', 'itau pj'],
            'pontuação vira espaço' => ['Banco (Alfa), Ltda.', 'banco alfa ltda'],
            'número é mantido' => ['Nubank 2', 'nubank 2'],
            'só pontuação' => ['!!! --- ...', ''],
            'vazio' => ['', ''],
            'só espaços' => ['   ', ''],
        ];
    }

    #[DataProvider('normalizados')]
    public function test_normalize(string $entrada, string $esperado): void
    {
        $this->assertSame($esperado, NameNormalizer::normalize($entrada));
    }

    public function test_normalize_e_idempotente(): void
    {
        $uma = NameNormalizer::normalize("  JOSÉ  d'Ávila-Souza ");

        $this->assertSame('jose davila souza', $uma);
        $this->assertSame($uma, NameNormalizer::normalize($uma));
    }

    public function test_words_separa_em_palavras_normalizadas(): void
    {
        $this->assertSame(['maria', 'da', 'silva'], NameNormalizer::words('  María  DA   Silva '));
    }

    public function test_words_vazio_quando_nao_sobra_nada(): void
    {
        $this->assertSame([], NameNormalizer::words(''));
        $this->assertSame([], NameNormalizer::words('  ... '));
    }
}
