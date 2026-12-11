<?php

namespace App\Domain\Backup;

use RuntimeException;

/**
 * O backup não foi feito (F4-04). A mensagem é em português e **nunca** leva a senha do banco: pode ir para a tela e para o log.
 */
final class BackupFailedException extends RuntimeException {}
