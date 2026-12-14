<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Mensagens da redefinição de senha (F6-03)
    |--------------------------------------------------------------------------
    |
    | 🔒 Nenhuma destas frases pode dizer se um e-mail tem conta:
    |
    | - `sent` e `throttled` são a MESMA frase: pedir o link responde igual para e-mail com conta, sem conta, de
    |   conta desativada ou repetido cedo demais (o `NeutralPasswordResetLinkResponse` ignora o motivo);
    | - `user` e `token` são a MESMA frase: na tela de senha nova, "e-mail sem conta" e "link errado ou vencido" não
    |   se distinguem. (Um teste confere as duas igualdades: mexer numa sem a outra reabre o vazamento.)
    |
    | `limite` é nosso (o framework não tem): o aviso do limite por IP, com os segundos que faltam.
    |
    */

    'reset' => 'Sua senha foi redefinida. Entre com a nova senha.',
    'sent' => 'Se esse e-mail tiver uma conta ativa, enviamos o link para redefinir a senha. Confira a caixa de entrada e o spam.',
    'throttled' => 'Se esse e-mail tiver uma conta ativa, enviamos o link para redefinir a senha. Confira a caixa de entrada e o spam.',
    'token' => 'O link de redefinição de senha é inválido ou expirou. Peça um novo.',
    'user' => 'O link de redefinição de senha é inválido ou expirou. Peça um novo.',
    'limite' => 'Muitos pedidos seguidos. Tente de novo em :seconds segundos.',

];
