<?php

namespace Tests\Unit\Proposals;

use App\Domain\Enums\AmountMode;
use App\Domain\Proposals\InvalidProposalPayload;
use App\Domain\Proposals\PayloadReader;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** O leitor tipado do `payload` das propostas (F2-05). Puro: sem banco. */
class PayloadReaderTest extends TestCase
{
    public function test_le_inteiros_e_textos(): void
    {
        $leitor = new PayloadReader(['n' => 7, 's' => 'abc', 'nulo' => null]);

        $this->assertSame(7, $leitor->int('n'));
        $this->assertSame('abc', $leitor->string('s'));
        $this->assertSame(7, $leitor->intOrNull('n'));
        $this->assertSame('abc', $leitor->stringOrNull('s'));
    }

    public function test_nulo_e_ausente_viram_nulo_nas_versoes_que_aceitam(): void
    {
        $leitor = new PayloadReader(['nulo' => null]);

        $this->assertNull($leitor->intOrNull('nulo'));
        $this->assertNull($leitor->intOrNull('ausente'));
        $this->assertNull($leitor->stringOrNull('nulo'));
        $this->assertNull($leitor->stringOrNull('ausente'));
    }

    public function test_has_enxerga_chave_com_valor_nulo_mas_nao_a_ausente(): void
    {
        $leitor = new PayloadReader(['nulo' => null]);

        $this->assertTrue($leitor->has('nulo'));
        $this->assertFalse($leitor->has('ausente'));
    }

    public function test_le_listas(): void
    {
        $leitor = new PayloadReader(['ids' => [3, 1, 2], 'nomes' => ['Bia', 'Bea'], 'vazia' => []]);

        $this->assertSame([3, 1, 2], $leitor->ints('ids'));
        $this->assertSame(['Bia', 'Bea'], $leitor->strings('nomes'));
        $this->assertSame([], $leitor->ints('vazia'));
        $this->assertSame([], $leitor->strings('vazia'));
    }

    public function test_le_lista_de_objetos_e_objeto_aninhado(): void
    {
        $leitor = new PayloadReader([
            'itens' => [['n' => 1], ['n' => 2]],
            'filho' => ['s' => 'x'],
            'filho_vazio' => [],
        ]);

        $itens = $leitor->items('itens');

        $this->assertCount(2, $itens);
        $this->assertSame(1, $itens[0]->int('n'));
        $this->assertSame(2, $itens[1]->int('n'));
        $this->assertSame('x', $leitor->child('filho')->string('s'));
        // `{}` chega do JSON como `[]`: é um objeto sem campos.
        $this->assertFalse($leitor->child('filho_vazio')->has('qualquer'));
    }

    public function test_le_dinheiro_competencia_data_e_enum(): void
    {
        $leitor = new PayloadReader([
            'valor' => '1250.50',
            'periodo' => '2027-01',
            'data' => '2026-12-10',
            'modo' => 'total',
        ]);

        $this->assertSame('1250.50', $leitor->money('valor')->amount());
        $this->assertSame('2027-01', $leitor->period('periodo')->value());
        $this->assertSame('2026-12-10', $leitor->date('data')->toDateString());
        $this->assertSame('00:00:00', $leitor->date('data')->toTimeString());
        $this->assertSame(AmountMode::Total, $leitor->enum('modo', AmountMode::class));
    }

    /** @return array<string, array{array<string, mixed>, Closure(PayloadReader): mixed}> */
    public static function leiturasInvalidas(): array
    {
        return [
            'int: texto com número' => [['x' => '7'], fn (PayloadReader $r) => $r->int('x')],
            'int: decimal' => [['x' => 7.0], fn (PayloadReader $r) => $r->int('x')],
            'int: nulo' => [['x' => null], fn (PayloadReader $r) => $r->int('x')],
            'int: ausente' => [[], fn (PayloadReader $r) => $r->int('x')],
            'intOrNull: texto' => [['x' => '7'], fn (PayloadReader $r) => $r->intOrNull('x')],
            'string: número' => [['x' => 7], fn (PayloadReader $r) => $r->string('x')],
            'string: ausente' => [[], fn (PayloadReader $r) => $r->string('x')],
            'stringOrNull: número' => [['x' => 7], fn (PayloadReader $r) => $r->stringOrNull('x')],
            'ints: não é lista' => [['x' => 5], fn (PayloadReader $r) => $r->ints('x')],
            'ints: objeto' => [['x' => ['a' => 1]], fn (PayloadReader $r) => $r->ints('x')],
            'ints: item de texto' => [['x' => [1, '2']], fn (PayloadReader $r) => $r->ints('x')],
            'ints: ausente' => [[], fn (PayloadReader $r) => $r->ints('x')],
            'strings: item numérico' => [['x' => ['a', 2]], fn (PayloadReader $r) => $r->strings('x')],
            'items: não é lista' => [['x' => 'a'], fn (PayloadReader $r) => $r->items('x')],
            'items: item não é objeto' => [['x' => [1, 2]], fn (PayloadReader $r) => $r->items('x')],
            'items: item é lista' => [['x' => [[1, 2]]], fn (PayloadReader $r) => $r->items('x')],
            'child: texto' => [['x' => 'a'], fn (PayloadReader $r) => $r->child('x')],
            'child: lista' => [['x' => [1, 2]], fn (PayloadReader $r) => $r->child('x')],
            'child: ausente' => [[], fn (PayloadReader $r) => $r->child('x')],
            'money: número' => [['x' => 10], fn (PayloadReader $r) => $r->money('x')],
            'money: texto qualquer' => [['x' => 'dez'], fn (PayloadReader $r) => $r->money('x')],
            'money: três casas' => [['x' => '10.999'], fn (PayloadReader $r) => $r->money('x')],
            'period: mês 13' => [['x' => '2027-13'], fn (PayloadReader $r) => $r->period('x')],
            'period: número' => [['x' => 202701], fn (PayloadReader $r) => $r->period('x')],
            'date: não existe' => [['x' => '2026-02-30'], fn (PayloadReader $r) => $r->date('x')],
            'date: formato brasileiro' => [['x' => '10/12/2026'], fn (PayloadReader $r) => $r->date('x')],
            'date: sem zero à esquerda' => [['x' => '2026-1-1'], fn (PayloadReader $r) => $r->date('x')],
            'date: ano zero' => [['x' => '0000-01-01'], fn (PayloadReader $r) => $r->date('x')],
            'date: com hora' => [['x' => '2026-12-10 10:00:00'], fn (PayloadReader $r) => $r->date('x')],
            'enum: valor desconhecido' => [['x' => 'xyz'], fn (PayloadReader $r) => $r->enum('x', AmountMode::class)],
            'enum: número' => [['x' => 1], fn (PayloadReader $r) => $r->enum('x', AmountMode::class)],
        ];
    }

    /**
     * @param  array<string, mixed>  $dados
     * @param  Closure(PayloadReader): mixed  $leitura
     */
    #[DataProvider('leiturasInvalidas')]
    public function test_valor_errado_lanca_erro_que_nomeia_o_campo(array $dados, Closure $leitura): void
    {
        try {
            $leitura(new PayloadReader($dados));
        } catch (InvalidProposalPayload $e) {
            $this->assertStringContainsString('"x"', $e->getMessage());

            return;
        }

        $this->fail('Devia ter lançado InvalidProposalPayload.');
    }
}
