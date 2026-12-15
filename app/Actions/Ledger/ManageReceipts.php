<?php

namespace App\Actions\Ledger;

use App\Domain\Actions\ActionException;
use App\Domain\Actions\CreateReceipt;
use App\Domain\Actions\DeleteReceipt;
use App\Domain\Actions\NewReceipt;
use App\Domain\Actions\ReceiptChange;
use App\Domain\Actions\ReceiptPatch;
use App\Domain\Actions\UpdateReceipt;
use App\Domain\Enums\AuditAction;
use App\Domain\Services\AuditRecorder;
use App\Domain\Services\ProposalValidator;
use App\Domain\Support\Money;
use App\Domain\Support\Period;
use App\Models\Receipt;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * O que o painel grava nos recebimentos (F6-07): o mesmo caminho do {@see ManageMovements}, sem parcelas nem escopo
 * (cada recebimento é independente). Devolve **quantas linhas mudaram**.
 */
final class ManageReceipts
{
    public function __construct(
        private readonly CreateReceipt $create,
        private readonly UpdateReceipt $update,
        private readonly DeleteReceipt $delete,
        private readonly ProposalValidator $validator,
        private readonly AuditRecorder $audit,
    ) {}

    /**
     * @throws ActionException
     * @throws AlertsNeedConfirmation
     */
    public function create(User $actor, NewReceipt $receipt, ?string $confirmed = null): int
    {
        return $this->write($actor, AuditAction::Create, function () use ($receipt, $confirmed): array {
            Confirmation::require($this->validator->createReceipts($receipt), $confirmed);

            return $this->create->handle($receipt);
        });
    }

    /**
     * `$desired` é o recebimento inteiro como a pessoa o quer; só o que mudou em relação ao gravado vai para a ação.
     * Sem mudança nenhuma, nada é gravado (devolve 0).
     *
     * @throws ActionException
     * @throws AlertsNeedConfirmation
     */
    public function update(User $actor, int $id, NewReceipt $desired, ?string $confirmed = null): int
    {
        return $this->write($actor, AuditAction::Update, function () use ($id, $desired, $confirmed): array {
            $patch = $this->patchFor($this->current($id), $desired);

            if ($patch->isEmpty()) {
                return [];
            }

            Confirmation::require($this->validator->updateReceipts([$id], $patch), $confirmed);

            return $this->update->handle([$id], $patch);
        });
    }

    /** @throws ActionException */
    public function delete(User $actor, int $id): int
    {
        return $this->write($actor, AuditAction::Delete, function () use ($id): array {
            Confirmation::require($this->validator->deleteReceipts([$id]), null);

            return $this->delete->handle([$id]);
        });
    }

    /**
     * @param  callable(): list<ReceiptChange>  $change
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
            Log::info('painel.recebimento_gravado', ['acao' => $action->value, 'linhas' => count($changes), 'por' => $actor->getKey()]);
        }

        return count($changes);
    }

    /** O recebimento que a pessoa abriu, travado: ele é a referência do que mudou. */
    private function current(int $id): Receipt
    {
        $receipt = Receipt::query()->lockForUpdate()->find($id);

        if ($receipt === null) {
            throw new ActionException("Recebimento #{$id} não existe ou já foi apagado.");
        }

        return $receipt;
    }

    private function patchFor(Receipt $current, NewReceipt $desired): ReceiptPatch
    {
        $patch = ReceiptPatch::none();

        if (! Money::of((string) $current->value)->equals($desired->value)) {
            $patch = $patch->value($desired->value);
        }

        if ($current->date_receipt?->toDateString() !== $desired->dateReceipt->toDateString()) {
            $patch = $patch->dateReceipt($desired->dateReceipt);
        }

        $period = Period::tryParse((string) $current->period);

        if ($period === null || ! $period->equals($desired->period)) {
            $patch = $patch->period($desired->period);
        }

        if ((int) $current->member_id !== $desired->memberId) {
            $patch = $patch->member($desired->memberId);
        }

        $text = trim((string) $current->description);

        if (($text === '' ? null : $text) !== $desired->description) {
            $patch = $patch->description($desired->description);
        }

        return $patch;
    }
}
