<?php

namespace App\Domain\Proposals;

use RuntimeException;

/**
 * O `payload` de uma pendência não tem o formato que o tipo dela exige. Quem grava o payload é o
 * próprio sistema ({@see Proposal::toPayload()}), então isto indica linha adulterada ou um bug,
 * nunca entrada do usuário: não é para ser mostrado como mensagem de uso.
 */
final class InvalidProposalPayload extends RuntimeException {}
