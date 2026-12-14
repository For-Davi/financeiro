<?php

namespace App\Domain\Services;

use App\Domain\Actions\EntityChange;
use App\Domain\Actions\MovementChange;
use App\Domain\Actions\ReceiptChange;
use App\Domain\Actions\UserChange;
use App\Domain\Enums\AuditAction;
use App\Domain\Enums\AuditSubject;
use App\Models\AuditLog;

/**
 * Grava em `audit_logs` o que as Actions fizeram (PROJETO.md, 4.2 e 6.4): uma linha por linha
 * alterada, todas com o mesmo `pending_action_id`, o `before`/`after` da mudança e, nos lançamentos,
 * o `group_id` da compra. É o que o `/desfazer` (F2-09) lê.
 *
 * As Actions não gravam auditoria (só elas sabem o "antes", mas quem sabe quem pediu e por qual
 * pendência é o serviço), então isto roda **na mesma transação** da gravação: ou as duas ficam, ou
 * nenhuma. Uma compra de 1000 parcelas vira poucos INSERTs, em lotes.
 *
 * Há dois autores (F6-05): o do bot ({@see self::record()}) e o do painel ({@see self::recordPanel()}). Linha do
 * painel não tem pendência, e é por isso que o `/desfazer` do bot não a alcança.
 */
final class AuditRecorder
{
    private const CHUNK = 200;

    /**
     * @param  int  $telegramUserId  `telegram_users.id` de quem pediu (o autor da pendência)
     * @param  list<MovementChange|ReceiptChange|EntityChange>  $changes
     */
    public function record(int $telegramUserId, ?string $pendingActionId, AuditAction $action, array $changes): void
    {
        // De propósito sem `user_id`: a gravação do bot não depende da coluna do painel.
        $this->write(['telegram_user_id' => $telegramUserId, 'pending_action_id' => $pendingActionId], $action, $changes);
    }

    /**
     * @param  int  $userId  `users.id` de quem fez a mudança no painel
     * @param  list<MovementChange|ReceiptChange|EntityChange|UserChange>  $changes
     */
    public function recordPanel(int $userId, AuditAction $action, array $changes): void
    {
        $this->write(['user_id' => $userId], $action, $changes);
    }

    /**
     * @param  array<string, int|string|null>  $author
     * @param  list<MovementChange|ReceiptChange|EntityChange|UserChange>  $changes
     */
    private function write(array $author, AuditAction $action, array $changes): void
    {
        // Inserção em lote não passa pelo Eloquent: o JSON e o `created_at` (fuso do app) são nossos.
        $now = now()->toDateTimeString();
        $rows = [];

        foreach ($changes as $change) {
            $rows[] = [
                ...$author,
                'action' => $action->value,
                'subject_type' => AuditSubject::forChange($change)->value,
                'subject_id' => $change->id,
                'group_id' => $change instanceof MovementChange ? $change->groupId() : null,
                'before' => $change->before === null ? null : json_encode($change->before, JSON_THROW_ON_ERROR),
                'after' => $change->after === null ? null : json_encode($change->after, JSON_THROW_ON_ERROR),
                'created_at' => $now,
            ];
        }

        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            AuditLog::query()->insert($chunk);
        }
    }
}
