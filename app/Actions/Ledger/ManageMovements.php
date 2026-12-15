<?php

namespace App\Actions\Ledger;

use App\Domain\Actions\ActionException;
use App\Domain\Actions\CreateMovements;
use App\Domain\Actions\DeleteMovements;
use App\Domain\Actions\MovementChange;
use App\Domain\Actions\MovementPatch;
use App\Domain\Actions\NewMovements;
use App\Domain\Actions\UpdateMovements;
use App\Domain\Enums\AuditAction;
use App\Domain\Services\AuditRecorder;
use App\Domain\Services\ProposalValidator;
use App\Domain\Support\Money;
use App\Domain\Support\Period;
use App\Models\Movement;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * O que o painel grava nos lançamentos (F6-07). As regras são as do bot: os mesmos erros e alertas do
 * `ProposalValidator` (seção 7.1) e as mesmas ações de domínio; aqui a mudança e a linha dela no histórico ficam na
 * mesma transação (ou as duas, ou nenhuma). Todos os métodos devolvem **quantas linhas mudaram**.
 *
 * Alerta não bloqueia, mas também não grava sozinho: veja {@see Confirmation}.
 */
final class ManageMovements
{
    public function __construct(
        private readonly CreateMovements $create,
        private readonly UpdateMovements $update,
        private readonly DeleteMovements $delete,
        private readonly ProposalValidator $validator,
        private readonly AuditRecorder $audit,
    ) {}

    /**
     * @param  string|null  $confirmed  a assinatura dos alertas que a pessoa já viu
     *
     * @throws ActionException
     * @throws AlertsNeedConfirmation
     */
    public function create(User $actor, NewMovements $purchase, ?string $confirmed = null): int
    {
        return $this->write($actor, AuditAction::Create, function () use ($purchase, $confirmed): array {
            Confirmation::require($this->validator->createMovements($purchase), $confirmed);

            return $this->create->handle($purchase);
        });
    }

    /**
     * Edita a parcela `$id` e, conforme `$reach`, as seguintes ou a compra inteira. Só o que **mudou** em relação à
     * parcela aberta vai para as linhas atingidas; sem mudança nenhuma, nada é gravado (devolve 0).
     *
     * @throws ActionException
     * @throws AlertsNeedConfirmation
     */
    public function update(User $actor, int $id, Reach $reach, DesiredMovement $desired, ?string $confirmed = null): int
    {
        return $this->write($actor, AuditAction::Update, function () use ($id, $reach, $desired, $confirmed): array {
            $anchor = $this->anchor($id);
            $scope = $reach->scopeFor($anchor);
            $patch = $this->patchFor($anchor, $desired, $reach);

            if ($patch->isEmpty()) {
                return [];
            }

            Confirmation::require($this->validator->updateMovements($scope, $patch), $confirmed);

            return $this->update->handle($scope, $patch);
        });
    }

    /**
     * Apaga (soft delete) a parcela `$id` e, conforme `$reach`, as seguintes ou a compra inteira.
     *
     * @throws ActionException
     */
    public function delete(User $actor, int $id, Reach $reach): int
    {
        return $this->write($actor, AuditAction::Delete, function () use ($id, $reach): array {
            $scope = $reach->scopeFor($this->anchor($id));

            Confirmation::require($this->validator->deleteMovements($scope), null);

            return $this->delete->handle($scope);
        });
    }

    /**
     * @param  callable(): list<MovementChange>  $change
     */
    private function write(User $actor, AuditAction $action, callable $change): int
    {
        $changes = DB::transaction(function () use ($actor, $action, $change): array {
            $done = $change();

            if ($done !== []) {
                $this->audit->recordPanel((int) $actor->getKey(), $action, $done);
            }

            return $done;
        });

        if ($changes !== []) {
            // 🔒 Só a ação e quantas linhas: nunca valor, devedor nem descrição no log.
            Log::info('painel.lancamento_gravado', ['acao' => $action->value, 'linhas' => count($changes), 'por' => $actor->getKey()]);
        }

        return count($changes);
    }

    /** A parcela que a pessoa abriu, travada: ela é a referência do que mudou. */
    private function anchor(int $id): Movement
    {
        $anchor = Movement::query()->lockForUpdate()->find($id);

        if ($anchor === null) {
            throw new ActionException("Lançamento #{$id} não existe ou já foi apagado.");
        }

        return $anchor;
    }

    /** O que mudou entre a parcela aberta e o que a pessoa quer; o que ficou igual não entra. */
    private function patchFor(Movement $anchor, DesiredMovement $desired, Reach $reach): MovementPatch
    {
        $patch = MovementPatch::none();

        if (! Money::of((string) $anchor->value)->equals($desired->value)) {
            $patch = $patch->value($desired->value);
        }

        if ($anchor->date_buy?->toDateString() !== $desired->dateBuy->toDateString()) {
            $patch = $patch->dateBuy($desired->dateBuy);
        }

        $current = Period::tryParse((string) $anchor->period);

        if ($current === null || ! $current->equals($desired->period)) {
            $patch = $this->withPeriod($patch, $current, $desired->period, $reach);
        }

        if ((int) $anchor->member_id !== $desired->memberId) {
            $patch = $patch->member($desired->memberId);
        }

        if (self::idOrNull($anchor->origin_id) !== $desired->originId) {
            $patch = $patch->origin($desired->originId);
        }

        if (self::idOrNull($anchor->category_id) !== $desired->categoryId) {
            $patch = $patch->category($desired->categoryId);
        }

        $text = trim((string) $anchor->description);

        if (($text === '' ? null : $text) !== $desired->description) {
            $patch = $patch->description($desired->description);
        }

        return $patch;
    }

    /**
     * Uma parcela: a competência nova vale como está. Várias: todas se deslocam pelo mesmo número de meses (o intervalo
     * entre as parcelas se mantém); a ação de domínio recusa o período exato em várias linhas.
     */
    private function withPeriod(MovementPatch $patch, ?Period $current, Period $wanted, Reach $reach): MovementPatch
    {
        if (! $reach->isMany()) {
            return $patch->period($wanted);
        }

        if ($current === null) {
            throw new ActionException('A competência dessa parcela não está num formato que dê para deslocar as outras junto; mexa só nela.');
        }

        return $patch->shiftPeriod($current->monthsUntil($wanted));
    }

    private static function idOrNull(mixed $id): ?int
    {
        return $id === null ? null : (int) $id;
    }
}
