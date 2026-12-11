<?php

namespace App\Ai\Tools;

use DomainException;

/**
 * O modelo mandou um argumento que não dá para usar (nome que não existe, nome ambíguo, data ilegível…).
 * A mensagem está em português e **volta ao modelo** como `{"erro": "…"}`, para ele corrigir o pedido ou
 * perguntar ao usuário. Não é falha do sistema: nada é reportado.
 */
final class ToolInputException extends DomainException {}
