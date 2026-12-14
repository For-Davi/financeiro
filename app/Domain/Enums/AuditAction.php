<?php

namespace App\Domain\Enums;

/**
 * O que uma linha de `audit_logs` registra (coluna `action`). É o que o `/desfazer` (F2-09) precisa
 * para saber como reverter: criar → apagar a linha, alterar → restaurar o `before`, apagar →
 * restaurar a linha, arquivar → desarquivar e vice-versa. Renomear é uma alteração (o `before` e o
 * `after` mostram o nome).
 *
 * `Undo` marca as linhas que o próprio `/desfazer` grava: cada uma já traz o `before`/`after` do que o
 * desfazer fez (apagar a linha criada, restaurar a apagada, voltar a alterada), então o log continua
 * contando a história inteira. O `/desfazer` não reverte um `Undo` (veja `UndoPlanner`).
 */
enum AuditAction: string
{
    case Create = 'create';
    case Update = 'update';
    case Delete = 'delete';
    case Archive = 'archive';
    case Unarchive = 'unarchive';
    case Undo = 'undo';

    /** Só em contas do painel (F6-05): conta não é arquivada nem excluída. */
    case Disable = 'disable';
    case Enable = 'enable';
}
