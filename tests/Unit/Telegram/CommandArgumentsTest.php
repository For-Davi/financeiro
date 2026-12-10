<?php

namespace Tests\Unit\Telegram;

use App\Telegram\Dev\CommandArguments;
use App\Telegram\Dev\DevCommandException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * O texto depois de `/lancar` ou `/receber` virando lista de argumentos (F2-08). Sem banco e sem
 * Telegram: só texto. Nomes fictícios.
 */
class CommandArgumentsTest extends TestCase
{
    /** @return array<string, array{0: string|null, 1: list<string>}> */
    public static function textos(): array
    {
        return [
            'vazio' => ['', []],
            'nulo' => [null, []],
            'só espaços' => ['   ', []],
            'palavras simples' => ['10 beatriz nubank 2027-01', ['10', 'beatriz', 'nubank', '2027-01']],
            'espaços a mais' => ["  10   beatriz\tnubank  ", ['10', 'beatriz', 'nubank']],
            'nome entre aspas' => ['10 "ana paula" nubank 2027-01 3x', ['10', 'ana paula', 'nubank', '2027-01', '3x']],
            'aspas do celular' => ['10 “ana paula” nubank', ['10', 'ana paula', 'nubank']],
            'espaços dentro das aspas são aparados' => ['10 " ana paula " nubank', ['10', 'ana paula', 'nubank']],
            'aspas com acento' => ['"joão da silva" 10', ['joão da silva', '10']],
            'valor com R$ colado' => ['R$10,50 beatriz', ['R$10,50', 'beatriz']],
        ];
    }

    /** @param  list<string>  $esperado */
    #[DataProvider('textos')]
    public function test_divide_em_argumentos(?string $texto, array $esperado): void
    {
        $this->assertSame($esperado, CommandArguments::split($texto));
    }

    public function test_aspas_abertas_e_nao_fechadas_sao_recusadas(): void
    {
        $this->expectException(DevCommandException::class);
        $this->expectExceptionMessage('Faltou fechar as aspas.');

        CommandArguments::split('10 "ana paula nubank 2027-01');
    }

    public function test_aspas_vazias_viram_argumento_vazio_para_o_resolvedor_recusar(): void
    {
        $this->assertSame(['10', '', 'nubank'], CommandArguments::split('10 "" nubank'));
    }
}
