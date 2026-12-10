<?php

namespace Tests\Unit\Actions;

use App\Domain\Actions\ActionException;
use App\Domain\Actions\MovementScope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Descrição do escopo de uma alteração/exclusão (F2-03). Pura: sem banco. */
class MovementScopeTest extends TestCase
{
    private const GRUPO = '0f8fad5b-d9cb-469f-a165-70867728950e';

    public function test_ids_ignora_repetidos_e_mantem_a_ordem(): void
    {
        $escopo = MovementScope::ids([5, 3, 5, 9, 3]);

        $this->assertSame([5, 3, 9], $escopo->ids);
        $this->assertTrue($escopo->isByIds());
        $this->assertNull($escopo->groupId);
    }

    public function test_only_e_ids_de_um_so(): void
    {
        $this->assertSame([7], MovementScope::only(7)->ids);
    }

    /** @return array<string, array{array<mixed>}> */
    public static function idsInvalidos(): array
    {
        return [
            'lista vazia' => [[]],
            'zero' => [[0]],
            'negativo' => [[3, -1]],
            'texto' => [['7']],
        ];
    }

    /** @param  array<mixed>  $ids */
    #[DataProvider('idsInvalidos')]
    public function test_ids_invalidos_sao_recusados(array $ids): void
    {
        $this->expectException(ActionException::class);

        MovementScope::ids($ids);
    }

    public function test_grupo_inteiro(): void
    {
        $escopo = MovementScope::group(self::GRUPO);

        $this->assertFalse($escopo->isByIds());
        $this->assertSame(self::GRUPO, $escopo->groupId);
        $this->assertNull($escopo->from);
        $this->assertNull($escopo->to);
    }

    public function test_intervalo_de_parcelas(): void
    {
        $emDiante = MovementScope::installments(self::GRUPO, 4);
        $faixa = MovementScope::installments(self::GRUPO, 4, 6);
        $uma = MovementScope::installments(self::GRUPO, 4, 4);

        $this->assertSame([4, null], [$emDiante->from, $emDiante->to]);
        $this->assertSame([4, 6], [$faixa->from, $faixa->to]);
        $this->assertSame([4, 4], [$uma->from, $uma->to]);
    }

    /** @return array<string, array{int, int|null}> */
    public static function intervalosInvalidos(): array
    {
        return [
            'começa em zero' => [0, null],
            'começa em negativo' => [-2, 3],
            'fim antes do começo' => [6, 4],
            'fim zero' => [1, 0],
        ];
    }

    #[DataProvider('intervalosInvalidos')]
    public function test_intervalo_invalido_e_recusado(int $de, ?int $ate): void
    {
        $this->expectException(ActionException::class);

        MovementScope::installments(self::GRUPO, $de, $ate);
    }

    public function test_grupo_que_nao_e_uuid_e_recusado(): void
    {
        $this->expectException(ActionException::class);
        $this->expectExceptionMessage('grupo inválido');

        MovementScope::group('nao-e-um-uuid');
    }

    public function test_intervalo_tambem_confere_o_uuid(): void
    {
        $this->expectException(ActionException::class);

        MovementScope::installments('123', 1);
    }
}
