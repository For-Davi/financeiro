<?php

namespace Tests\Feature\Models;

use App\Domain\Enums\OriginKind;
use App\Models\Category;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use App\Models\Receipt;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Schema e models de domínio (F1-01). Roda no banco financeiro_test (ver a trava em Tests\TestCase).
 * Só nomes fictícios.
 */
class DomainModelsTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{member: Member, origin: Origin, category: Category, movement: Movement} */
    private function cenario(): array
    {
        $member = Member::create(['name' => 'Fulano', 'aliases' => ['Ful']]);
        $origin = Origin::create([
            'name' => 'Nubank',
            'kind' => OriginKind::Card,
            'payday' => 10,
            'member_id' => $member->id,
        ]);
        $category = Category::create(['name' => 'Mercado']);
        $movement = Movement::create([
            'group_id' => (string) Str::uuid(),
            'value' => '10',
            'date_buy' => '2026-12-10',
            'period' => '2027-01',
            'member_id' => $member->id,
            'origin_id' => $origin->id,
            'category_id' => $category->id,
            'installment' => '1/1',
        ]);

        return compact('member', 'origin', 'category', 'movement');
    }

    public function test_lancamento_carrega_relacionamentos_e_casts(): void
    {
        ['member' => $member, 'origin' => $origin, 'movement' => $movement] = $this->cenario();

        $movement = Movement::query()->findOrFail($movement->id);

        $this->assertSame('10.00', $movement->value);
        $this->assertInstanceOf(CarbonInterface::class, $movement->date_buy);
        $this->assertSame('2026-12-10', $movement->date_buy->toDateString());
        $this->assertSame('2027-01', $movement->period);
        $this->assertSame('1/1', $movement->installment);
        $this->assertSame($member->id, $movement->member->id);
        $this->assertSame('Mercado', $movement->category->name);
        $this->assertSame(OriginKind::Card, $movement->origin->kind);
        $this->assertSame(10, $movement->origin->payday);
        $this->assertSame($member->id, $origin->fresh()->member->id);
        $this->assertSame(['Ful'], $member->fresh()->aliases);
        $this->assertCount(1, $member->movements);
        $this->assertCount(1, $member->origins);
    }

    public function test_origem_sem_tipo_informado_fica_como_other(): void
    {
        $origin = Origin::create(['name' => 'Lote 1'])->fresh();

        $this->assertSame(OriginKind::Other, $origin->kind);
        $this->assertNull($origin->payday);
        $this->assertNull($origin->member_id);
    }

    public function test_dinheiro_nao_passa_por_float(): void
    {
        $member = Member::create(['name' => 'Fulano']);

        foreach (['0.10', '0.10', '0.10'] as $valor) {
            Movement::create(['value' => $valor, 'period' => '2027-01', 'member_id' => $member->id]);
        }
        Receipt::create(['value' => '1250.50', 'period' => '2027-01', 'member_id' => $member->id]);

        // Em float, 0.1 + 0.1 + 0.1 daria 0.30000000000000004.
        $this->assertSame('0.30', (string) Movement::query()->selectRaw('SUM(value) as total')->value('total'));
        $this->assertSame('1250.50', Receipt::query()->firstOrFail()->value);
    }

    public function test_lancamentos_e_recebimentos_usam_soft_delete(): void
    {
        ['movement' => $movement, 'member' => $member] = $this->cenario();
        $receipt = Receipt::create(['value' => '5', 'period' => '2027-01', 'member_id' => $member->id]);

        $movement->delete();
        $receipt->delete();

        $this->assertSame(0, Movement::count());
        $this->assertSame(1, Movement::withTrashed()->count());
        $this->assertTrue(Movement::withTrashed()->firstOrFail()->trashed());
        $this->assertSame(0, Receipt::count());
        $this->assertSame(1, Receipt::withTrashed()->count());
    }

    public function test_entidade_em_uso_nao_pode_ser_excluida(): void
    {
        ['member' => $member, 'origin' => $origin, 'category' => $category] = $this->cenario();

        // RESTRICT: só arquivar (PROJETO.md, regra 7.7).
        $this->assertThrows(fn () => $member->delete(), QueryException::class);
        $this->assertThrows(fn () => $origin->delete(), QueryException::class);
        $this->assertThrows(fn () => $category->delete(), QueryException::class);

        $this->assertSame(1, Member::count());
        $this->assertSame(1, Origin::count());
        $this->assertSame(1, Category::count());
    }

    public function test_recebimento_de_membro_tambem_trava_a_exclusao_dele(): void
    {
        $member = Member::create(['name' => 'Fulano']);
        Receipt::create(['value' => '5', 'period' => '2027-01', 'member_id' => $member->id]);

        $this->assertThrows(fn () => $member->delete(), QueryException::class);
    }

    public function test_escopo_active_exclui_os_arquivados(): void
    {
        Member::create(['name' => 'Ativo']);
        $arquivado = Member::create(['name' => 'Arquivado']);
        $arquivado->forceFill(['archived_at' => now()])->save();

        $this->assertSame(['Ativo'], Member::active()->pluck('name')->all());
        $this->assertTrue($arquivado->fresh()->isArchived());
        $this->assertFalse(Member::active()->firstOrFail()->isArchived());
    }

    public function test_indices_previstos_na_secao_6_3_existem(): void
    {
        $this->assertTrue(Schema::hasIndex('movements', ['member_id', 'period']));
        $this->assertTrue(Schema::hasIndex('movements', ['origin_id', 'period']));
        $this->assertTrue(Schema::hasIndex('movements', ['period']));
        $this->assertTrue(Schema::hasIndex('movements', ['group_id']));
        $this->assertTrue(Schema::hasIndex('receipts', ['member_id', 'period']));
        $this->assertTrue(Schema::hasIndex('members', ['name']));
    }
}
