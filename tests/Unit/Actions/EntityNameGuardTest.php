<?php

namespace Tests\Unit\Actions;

use App\Domain\Actions\ActionException;
use App\Domain\Actions\EntityNameGuard;
use App\Domain\Services\NameResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Regras de forma do nome de uma entidade (F2-03). Puro: sem banco (a parte do banco está nos testes das Actions). */
class EntityNameGuardTest extends TestCase
{
    private EntityNameGuard $guard;

    protected function setUp(): void
    {
        parent::setUp();

        $this->guard = new EntityNameGuard(new NameResolver);
    }

    /** @return array<string, array{string, string}> */
    public static function textosLimpos(): array
    {
        return [
            'já limpo' => ['Nubank', 'Nubank'],
            'espaços das pontas' => ['  Nubank  ', 'Nubank'],
            'espaços repetidos' => ['Mercado    Livre', 'Mercado Livre'],
            'tab e quebra de linha' => ["\tMercado\nLivre\r\n", 'Mercado Livre'],
            'espaço não separável' => ["Mercado\u{00A0}\u{00A0}Livre", 'Mercado Livre'],
            'acento e caixa ficam' => ['  ITAÚ  Personnalité ', 'ITAÚ Personnalité'],
            'só espaços' => ["  \u{00A0}  ", ''],
            'vazio' => ['', ''],
        ];
    }

    #[DataProvider('textosLimpos')]
    public function test_clean(string $entrada, string $esperado): void
    {
        $this->assertSame($esperado, EntityNameGuard::clean($entrada));
    }

    public function test_nome_valido_passa(): void
    {
        $this->guard->assertValid('Nubank');
        $this->guard->assertValid('3M');
        $this->guard->assertValid('Itaú-PJ');

        $this->addToAssertionCount(3);
    }

    public function test_vazio_pede_o_nome(): void
    {
        $this->assertRecusado('', 'Informe o nome.');
    }

    public function test_apelido_vazio_pede_o_apelido(): void
    {
        $this->assertRecusado('', 'Informe o apelido.', 'apelido');
    }

    public function test_so_pontuacao_nao_tem_letras_nem_numeros(): void
    {
        $this->assertRecusado('!!!', 'O nome «!!!» precisa ter letras ou números.');
        $this->assertRecusado('---', 'precisa ter letras ou números');
        $this->assertRecusado('???', 'O apelido «???» precisa ter letras ou números.', 'apelido');
    }

    public function test_o_limite_e_de_120_caracteres_contados_em_letras_e_nao_em_bytes(): void
    {
        $this->guard->assertValid(str_repeat('a', 120));
        $this->guard->assertValid(str_repeat('é', 120)); // 240 bytes, 120 caracteres

        $this->addToAssertionCount(2);

        $this->assertRecusado(str_repeat('a', 121), 'O nome pode ter no máximo 120 caracteres.');
        $this->assertRecusado(str_repeat('a', 121), 'O apelido pode ter no máximo 120 caracteres.', 'apelido');
        $this->assertRecusado(str_repeat('é', 121), 'no máximo 120 caracteres');
    }

    private function assertRecusado(string $texto, string $trecho, string $what = 'nome'): void
    {
        try {
            $this->guard->assertValid($texto, $what);
            $this->fail('Deveria ter recusado.');
        } catch (ActionException $e) {
            $this->assertStringContainsString($trecho, $e->getMessage());
        }
    }
}
