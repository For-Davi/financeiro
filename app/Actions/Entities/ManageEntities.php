<?php

namespace App\Actions\Entities;

use App\Domain\Actions\ActionException;
use App\Domain\Actions\ArchiveEntity;
use App\Domain\Actions\CreateEntity;
use App\Domain\Actions\EntityChange;
use App\Domain\Actions\NewEntity;
use App\Domain\Actions\UnarchiveEntity;
use App\Domain\Actions\UpdateEntity;
use App\Domain\Enums\AuditAction;
use App\Domain\Enums\EntityKind;
use App\Domain\Services\AuditRecorder;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * O que o painel grava nos cadastros de devedor, origem e categoria (F6-06). As regras são as das ações de domínio,
 * as mesmas do bot; aqui a mudança e a linha dela no histórico ficam na mesma transação: ou as duas, ou nenhuma.
 * Entidade nunca é excluída, só arquivada.
 */
final class ManageEntities
{
    public function __construct(
        private readonly CreateEntity $create,
        private readonly UpdateEntity $update,
        private readonly ArchiveEntity $archive,
        private readonly UnarchiveEntity $unarchive,
        private readonly AuditRecorder $audit,
    ) {}

    /** @throws ActionException */
    public function create(User $actor, NewEntity $new): void
    {
        $this->write($actor, AuditAction::Create, fn (): EntityChange => $this->create->handle($new));
    }

    /**
     * Salvar sem mudar nada não entra no histórico.
     *
     * @throws ActionException
     */
    public function update(User $actor, int $id, NewEntity $desired): void
    {
        $this->write($actor, AuditAction::Update, fn (): ?EntityChange => $this->update->handle($id, $desired));
    }

    /** @throws ActionException */
    public function archive(User $actor, EntityKind $kind, int $id): void
    {
        $this->write($actor, AuditAction::Archive, fn (): EntityChange => $this->archive->handle($kind, $id));
    }

    /** @throws ActionException */
    public function unarchive(User $actor, EntityKind $kind, int $id): void
    {
        $this->write($actor, AuditAction::Unarchive, fn (): EntityChange => $this->unarchive->handle($kind, $id));
    }

    /** @param  Closure(): ?EntityChange  $change */
    private function write(User $actor, AuditAction $action, Closure $change): void
    {
        $done = DB::transaction(function () use ($actor, $action, $change): ?EntityChange {
            $done = $change();

            if ($done !== null) {
                $this->audit->recordPanel((int) $actor->getKey(), $action, [$done]);
            }

            return $done;
        });

        if ($done !== null) {
            // 🔒 Só tipo e ids: nunca o nome de um devedor no log.
            Log::info('painel.cadastro_gravado', [
                'acao' => $action->value,
                'tipo' => $done->kind->value,
                'id' => $done->id,
                'por' => $actor->getKey(),
            ]);
        }
    }
}
