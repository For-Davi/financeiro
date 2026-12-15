<?php

namespace App\Actions\Ledger;

use App\Domain\Actions\ActionException;
use App\Domain\Services\ValidationResult;

/**
 * Erros e alertas da seção 7.1 no painel. No bot o preview mostra os alertas e a pessoa clica em confirmar; aqui o
 * formulário volta com os avisos e o administrador grava "assim mesmo".
 *
 * A confirmação vale **para aqueles alertas**: ela leva a assinatura do texto que a pessoa viu. Se ela mudar um campo
 * depois do aviso e isso gerar um alerta novo, a assinatura não bate e os avisos aparecem de novo, em vez de gravar
 * algo que ninguém viu.
 */
final class Confirmation
{
    /**
     * @param  string|null  $confirmed  a assinatura que o formulário devolveu (ou `null` na primeira tentativa)
     *
     * @throws ActionException há erro: bloqueia, com as mensagens
     * @throws AlertsNeedConfirmation há alerta que a pessoa ainda não confirmou
     */
    public static function require(ValidationResult $result, ?string $confirmed): void
    {
        if (! $result->isValid()) {
            throw new ActionException(implode("\n", $result->errorMessages()));
        }

        if (! $result->hasWarnings()) {
            return;
        }

        $messages = $result->warningMessages();
        $signature = self::signature($messages);

        if ($confirmed === null || ! hash_equals($signature, $confirmed)) {
            throw new AlertsNeedConfirmation($messages, $signature);
        }
    }

    /** @param  list<string>  $messages */
    public static function signature(array $messages): string
    {
        return substr(hash('sha256', implode("\n", $messages)), 0, 16);
    }
}
