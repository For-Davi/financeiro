<?php

namespace App\Domain\Enums;

/**
 * O que uma linha de `audit_logs` registra (coluna `action`). É o que o `/desfazer` (F2-09) precisa
 * para saber como reverter: criar → apagar a linha, alterar → restaurar o `before`, apagar →
 * restaurar a linha, arquivar → desarquivar e vice-versa. Renomear é uma alteração (o `before` e o
 * `after` mostram o nome).
 */
enum AuditAction: string
{
    case Create = 'create';
    case Update = 'update';
    case Delete = 'delete';
    case Archive = 'archive';
    case Unarchive = 'unarchive';
}
