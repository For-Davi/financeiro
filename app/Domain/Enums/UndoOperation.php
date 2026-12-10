<?php

namespace App\Domain\Enums;

/**
 * O que o `/desfazer` faz numa linha para reverter o que a ação original fez (F2-09). Decidido só pelo
 * `before`/`after` que o `audit_logs` guardou, nunca pelo texto da proposta:
 *
 *  - lançamento/recebimento: a ação **criou** → `Remove` (apaga, soft delete); **apagou** → `Restore`
 *    (tira o `deleted_at`); **alterou** → `Revert` (volta os campos para o `before`);
 *  - entidade (que nunca é excluída): a ação **criou** ou **desarquivou** → `Archive`; **arquivou** →
 *    `Unarchive`; **renomeou** → `Rename` (volta o nome).
 */
enum UndoOperation: string
{
    case Remove = 'remove';
    case Restore = 'restore';
    case Revert = 'revert';
    case Archive = 'archive';
    case Unarchive = 'unarchive';
    case Rename = 'rename';
}
