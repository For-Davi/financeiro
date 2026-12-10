<?php

namespace App\Telegram\Dev;

use RuntimeException;

/**
 * O usuário digitou um comando de desenvolvimento que não dá para executar (faltou dado, nome que não
 * existe, texto que não é parcela…). A mensagem já está em português e é mostrada ao usuário como está.
 */
final class DevCommandException extends RuntimeException {}
