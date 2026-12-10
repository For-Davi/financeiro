<?php

namespace Tests\Feature\Domain\Concerns;

use App\Domain\Actions\NewMovements;
use App\Domain\Actions\NewReceipt;
use App\Domain\Enums\AmountMode;
use App\Domain\Proposals\CreateMovementsProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Services\PendingActionService;
use App\Domain\Support\Money;
use App\Domain\Support\Period;
use App\Models\AuditLog;
use App\Models\Member;
use App\Models\Movement;
use App\Models\PendingAction;
use App\Models\Receipt;
use App\Models\TelegramUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Apoio dos testes do `PendingActionService` (F2-05): um autor admin (no `.env` simulado), o serviço,
 * o "hoje" congelado em 10/12/2026 e atalhos para propor e para contar linhas do banco.
 * Só nomes e IDs fictícios.
 */
trait MakesPendingActions
{
    use FixesProposalRules;

    protected TelegramUser $autor;

    protected PendingActionService $servico;

    protected function prepararServico(): void
    {
        $this->fixarHojeELimites();

        $this->autor = TelegramUser::factory()->admin()->create();
        $this->tornarAdmin($this->autor);
        $this->servico = $this->app->make(PendingActionService::class);
    }

    /** Põe estes usuários na lista de admins do `.env` simulado (os que já estavam continuam). */
    protected function tornarAdmin(TelegramUser ...$usuarios): void
    {
        $atuais = config('financeiro.telegram.admin_ids', []);

        config([
            'financeiro.telegram.admin_ids' => [...$atuais, ...array_map(fn (TelegramUser $u): int => $u->telegram_id, $usuarios)],
            'financeiro.telegram.allowed_ids' => [],
        ]);
    }

    /** Tira todos os admins do `.env` simulado (o autor "perdeu o acesso"). */
    protected function removerAdmins(): void
    {
        config(['financeiro.telegram.admin_ids' => [], 'financeiro.telegram.allowed_ids' => []]);
    }

    /** Propõe como o autor padrão (ou como `$autor`) e exige que a proposta seja aceita. */
    protected function propor(Proposal $proposta, ?TelegramUser $autor = null): PendingAction
    {
        $autor ??= $this->autor;

        $resultado = $this->servico->propose($autor, $autor->telegram_id, $proposta);

        $this->assertTrue(
            $resultado->accepted(),
            'A proposta devia ser aceita; erros: '.implode(' | ', $resultado->validation->errorMessages()),
        );
        $this->assertNotNull($resultado->pending);

        return $resultado->pending;
    }

    /** Uma compra à vista (ou parcelada) simples: valor por parcela, 2027-01, comprada em 10/12/2026. */
    protected function compra(Member $devedor, string $valor = '100', int $parcelas = 1, ?string $descricao = null): NewMovements
    {
        return new NewMovements(
            Money::of($valor),
            AmountMode::PerInstallment,
            $parcelas,
            Period::of(2027, 1),
            CarbonImmutable::parse('2026-12-10'),
            $devedor->id,
            description: $descricao,
        );
    }

    protected function propostaDeLancar(Member $devedor, string $valor = '100', int $parcelas = 1): CreateMovementsProposal
    {
        return new CreateMovementsProposal($this->compra($devedor, $valor, $parcelas));
    }

    protected function recebimento(Member $devedor, string $valor = '300'): NewReceipt
    {
        return new NewReceipt(Money::of($valor), Period::of(2026, 12), CarbonImmutable::parse('2026-12-10'), $devedor->id);
    }

    /** Arquiva direto no banco (`archived_at` não é preenchível em massa), como se outro pedido tivesse arquivado. */
    protected function arquivar(Model $entidade): void
    {
        $entidade->forceFill(['archived_at' => now()])->save();
    }

    protected function totalDeLancamentos(): int
    {
        return Movement::query()->withTrashed()->count();
    }

    protected function totalDeRecebimentos(): int
    {
        return Receipt::query()->withTrashed()->count();
    }

    protected function totalDeAuditorias(): int
    {
        return AuditLog::query()->count();
    }
}
