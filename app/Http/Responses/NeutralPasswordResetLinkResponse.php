<?php

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;

/**
 * 🔒 A resposta de "esqueci a senha" é SEMPRE a mesma (F6-03).
 *
 * O Fortify tem uma resposta de sucesso e uma de falha para o pedido do link, e a de falha diria "não encontramos um
 * usuário com esse e-mail" (e, num segundo pedido em menos de 60 s, "aguarde"): quem digita e-mails descobriria quais
 * têm conta. Aqui a falha do broker (e-mail sem conta, pedido repetido cedo demais) vira a mesma frase do sucesso.
 * O formato inválido de e-mail continua sendo erro de validação (isso não depende de a conta existir).
 *
 * O parâmetro `$status` existe só porque o Fortify cria a resposta passando-o; é ignorado de propósito.
 */
class NeutralPasswordResetLinkResponse implements FailedPasswordResetLinkRequestResponse
{
    public function __construct(string $status) {}

    public function toResponse($request)
    {
        return $request->wantsJson()
            ? new JsonResponse(['message' => __('passwords.sent')], 200)
            : back()->with('status', __('passwords.sent'));
    }
}
