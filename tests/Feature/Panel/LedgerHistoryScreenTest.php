<?php

namespace Tests\Feature\Panel;

use App\Domain\Actions\CreateMovements;
use App\Domain\Actions\NewMovements;
use App\Domain\Enums\AmountMode;
use App\Domain\Support\Money;
use App\Domain\Support\Period;
use App\Models\Category;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use App\Models\Receipt;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * F6-07: o que o painel grava em lançamentos e recebimentos aparece na tela de histórico, em português e com o autor do
 * painel. (A tela em si: `HistoryScreenTest`; a gravação: `MovementManagementTest` e `ReceiptManagementTest`.)
 */
class LedgerHistoryScreenTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Member $devedor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00:00'));
        $this->withoutVite();

        $this->admin = User::factory()->admin()->create(['name' => 'Ana']);
        $this->devedor = Member::factory()->create(['name' => 'Beatriz']);
    }

    /** @return list<array<string, mixed>> as linhas do histórico, da mais velha para a mais nova */
    private function historico(?User $quem = null): array
    {
        $linhas = $this->actingAs($quem ?? $this->admin)->get('/historico')->assertOk()->viewData('page')['props']['entries']['data'];

        return array_reverse($linhas);
    }

    public function test_o_historico_mostra_o_que_o_painel_fez_nos_lancamentos(): void
    {
        $origem = Origin::factory()->create(['name' => 'Nubank']);
        $categoria = Category::factory()->create(['name' => 'Mercado']);

        $this->actingAs($this->admin)->post('/lancamentos', [
            'value' => '100,00', 'mode' => 'per_installment', 'quantity' => 2, 'date_buy' => '2026-12-10', 'period' => '2027-01',
            'member_id' => $this->devedor->id, 'origin_id' => $origem->id, 'category_id' => $categoria->id, 'description' => 'Geladeira',
        ])->assertSessionHasNoErrors();

        [$p1, $p2] = Movement::query()->orderBy('id')->get()->all();

        $this->actingAs($this->admin)->put("/lancamentos/{$p1->id}", [
            'value' => '150,00', 'date_buy' => '2026-12-10', 'period' => '2027-01', 'member_id' => $this->devedor->id,
            'origin_id' => $origem->id, 'category_id' => 'none', 'description' => 'Geladeira', 'scope' => 'grupo',
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->delete("/lancamentos/{$p2->id}", ['scope' => 'so_esta'])->assertSessionHasNoErrors();

        $linhas = $this->historico();

        // criou 2, alterou 2, apagou 1
        $this->assertSame(['Criou', 'Criou', 'Alterou', 'Alterou', 'Apagou'], array_column($linhas, 'action'));
        $this->assertSame(['Ana'], array_unique(array_column($linhas, 'author')));
        $this->assertSame(['panel'], array_unique(array_column($linhas, 'source')));
        $this->assertSame("Lançamento #{$p1->id}", $linhas[0]['subject']);

        $edicao = $linhas[2];

        $this->assertFalse($edicao['is_new']);
        $this->assertContains(['field' => 'Valor', 'from' => 'R$ 100,00', 'to' => 'R$ 150,00'], $edicao['changes']);
        $this->assertContains(['field' => 'Categoria', 'from' => 'Mercado', 'to' => null], $edicao['changes']);
        $this->assertSame(['Valor', 'Categoria'], array_column($edicao['changes'], 'field'), 'só o que mudou');
    }

    public function test_o_historico_mostra_o_que_o_painel_fez_nos_recebimentos(): void
    {
        $this->actingAs($this->admin)->post('/recebimentos', [
            'value' => '300,00', 'period' => '2026-12', 'date_receipt' => '2026-12-14', 'member_id' => $this->devedor->id, 'description' => 'Pix',
        ])->assertSessionHasNoErrors();

        $recebimento = Receipt::query()->sole();

        $this->actingAs($this->admin)->put("/recebimentos/{$recebimento->id}", [
            'value' => '350,00', 'period' => '2026-12', 'date_receipt' => '2026-12-14', 'member_id' => $this->devedor->id, 'description' => 'Pix',
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->delete("/recebimentos/{$recebimento->id}")->assertSessionHasNoErrors();

        $linhas = $this->historico();

        $this->assertSame(['Criou', 'Alterou', 'Apagou'], array_column($linhas, 'action'));
        $this->assertSame(["Recebimento #{$recebimento->id}"], array_unique(array_column($linhas, 'subject')));
        $this->assertSame(['panel'], array_unique(array_column($linhas, 'source')));
        $this->assertContains(['field' => 'Valor', 'from' => 'R$ 300,00', 'to' => 'R$ 350,00'], $linhas[1]['changes']);
    }

    public function test_o_visualizador_ve_o_historico_dos_lancamentos_do_painel(): void
    {
        app(CreateMovements::class)->handle(new NewMovements(Money::of('10'), AmountMode::PerInstallment, 1, Period::of(2027, 1), CarbonImmutable::parse('2026-12-10'), $this->devedor->id));
        $this->actingAs($this->admin)->post('/recebimentos', [
            'value' => '300,00', 'period' => '2026-12', 'date_receipt' => '2026-12-14', 'member_id' => $this->devedor->id, 'description' => null,
        ])->assertSessionHasNoErrors();

        $linhas = $this->historico(User::factory()->viewer()->create());

        $this->assertSame(['Criou'], array_column($linhas, 'action'));
        $this->assertStringStartsWith('Recebimento #', $linhas[0]['subject']);
    }
}
