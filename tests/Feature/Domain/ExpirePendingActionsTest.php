<?php

namespace Tests\Feature\Domain;

use App\Domain\Enums\PendingStatus;
use App\Models\Member;
use App\Models\PendingAction;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Feature\Domain\Concerns\MakesPendingActions;
use Tests\TestCase;

/** Expirar o que passou do prazo, pelo serviço e pelo comando `pending:expire` (F2-05). Banco `financeiro_test`. */
class ExpirePendingActionsTest extends TestCase
{
    use MakesPendingActions;
    use RefreshDatabase;

    private Member $devedor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararServico();
        $this->devedor = Member::factory()->create();
    }

    private function statusDe(PendingAction $pendencia): PendingStatus
    {
        return $pendencia->fresh()->status;
    }

    public function test_marca_so_as_vencidas(): void
    {
        $velha = $this->propor($this->propostaDeLancar($this->devedor, '1'));      // vence 12:30
        $this->travelTo(CarbonImmutable::parse('2026-12-10 12:20:00'));
        $nova = $this->propor($this->propostaDeLancar($this->devedor, '2'));       // vence 12:50

        $this->travelTo(CarbonImmutable::parse('2026-12-10 12:35:00'));
        $expiradas = $this->servico->expireOverdue();

        $this->assertSame([$velha->id], $expiradas->pluck('id')->all());
        $this->assertSame(PendingStatus::Expired, $this->statusDe($velha));
        $this->assertSame(PendingStatus::Pending, $this->statusDe($nova));
    }

    public function test_no_instante_do_vencimento_ja_conta_como_vencida(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));

        $this->travelTo(CarbonImmutable::parse('2026-12-10 12:29:59'));
        $this->assertCount(0, $this->servico->expireOverdue());

        $this->travelTo(CarbonImmutable::parse('2026-12-10 12:30:00'));
        $this->assertSame([$pendencia->id], $this->servico->expireOverdue()->pluck('id')->all());
    }

    public function test_o_que_ja_foi_resolvido_nao_e_mexido_mesmo_com_prazo_vencido(): void
    {
        $vencida = ['expires_at' => now()->subHour()];
        $confirmada = PendingAction::factory()->confirmed()->create($vencida);
        $cancelada = PendingAction::factory()->cancelled()->create($vencida);
        $falhou = PendingAction::factory()->failed()->create($vencida);
        $jaExpirada = PendingAction::factory()->expired()->create($vencida);

        $expiradas = $this->servico->expireOverdue();

        $this->assertCount(0, $expiradas);
        $this->assertSame(PendingStatus::Confirmed, $this->statusDe($confirmada));
        $this->assertSame(PendingStatus::Cancelled, $this->statusDe($cancelada));
        $this->assertSame(PendingStatus::Failed, $this->statusDe($falhou));
        $this->assertSame(PendingStatus::Expired, $this->statusDe($jaExpirada));
    }

    public function test_devolve_da_mais_antiga_para_a_mais_nova(): void
    {
        $primeira = $this->propor($this->propostaDeLancar($this->devedor, '1'));
        $this->travelTo(CarbonImmutable::parse('2026-12-10 12:05:00'));
        $segunda = $this->propor($this->propostaDeLancar($this->devedor, '2'));

        $this->travelTo(CarbonImmutable::parse('2026-12-11 08:00:00'));

        $this->assertSame([$primeira->id, $segunda->id], $this->servico->expireOverdue()->pluck('id')->all());
    }

    public function test_rodar_de_novo_nao_devolve_as_mesmas(): void
    {
        $this->propor($this->propostaDeLancar($this->devedor));
        $this->travelTo(CarbonImmutable::parse('2026-12-10 13:00:00'));

        $this->assertCount(1, $this->servico->expireOverdue());
        $this->assertCount(0, $this->servico->expireOverdue());
    }

    public function test_expirar_nao_grava_nada_no_dominio_nem_na_auditoria(): void
    {
        $this->propor($this->propostaDeLancar($this->devedor, '100', 3));
        $this->travelTo(CarbonImmutable::parse('2026-12-10 13:00:00'));

        $this->servico->expireOverdue();

        $this->assertSame(0, $this->totalDeLancamentos());
        $this->assertSame(0, $this->totalDeAuditorias());
    }

    public function test_o_comando_marca_e_conta(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));
        $this->travelTo(CarbonImmutable::parse('2026-12-10 13:00:00'));

        $this->artisan('pending:expire')
            ->expectsOutputToContain('1 proposta(s) marcada(s) como expirada(s).')
            ->assertSuccessful();

        $this->assertSame(PendingStatus::Expired, $this->statusDe($pendencia));
    }

    public function test_o_comando_sem_nada_vencido_avisa_e_termina_bem(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));

        $this->artisan('pending:expire')
            ->expectsOutputToContain('Nenhuma proposta vencida.')
            ->assertSuccessful();

        $this->assertSame(PendingStatus::Pending, $this->statusDe($pendencia));
    }

    public function test_o_comando_esta_agendado_a_cada_minuto_sem_sobreposicao(): void
    {
        Artisan::all(); // carrega routes/console.php, onde o agendamento é declarado

        $eventos = collect($this->app->make(Schedule::class)->events())
            ->filter(fn ($evento): bool => str_contains((string) $evento->command, 'pending:expire'));

        $this->assertCount(1, $eventos);
        $this->assertSame('* * * * *', $eventos->first()->expression);
        $this->assertTrue($eventos->first()->withoutOverlapping);
    }
}
