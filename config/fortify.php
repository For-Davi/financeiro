<?php

use Laravel\Fortify\Features;

/*
|--------------------------------------------------------------------------
| Laravel Fortify — painel web (Fase 6)
|--------------------------------------------------------------------------
|
| Só login, logout e redefinição de senha por e-mail. Não há cadastro aberto
| (quem cria usuários é o administrador, F6-04), nem verificação de e-mail,
| duas etapas ou passkeys. Para ligar qualquer um deles é preciso decidir de
| novo: cada recurso traz rotas e telas que hoje não existem.
|
*/

return [

    'guard' => 'web',

    'passwords' => 'users',

    'username' => 'email',

    'email' => 'email',

    'lowercase_usernames' => true,

    'home' => '/dashboard',

    'prefix' => '',

    'domain' => null,

    // `throttle:password-reset` vale para todas as rotas do Fortify, mas só limita o pedido do link e a gravação da
    // senha nova (o limitador olha o nome da rota; ver o FortifyServiceProvider).
    // 🔒 `active` vale também nas rotas do Fortify (F6-10): conta desativada não usa nem as que o pacote registra
    // sozinho (confirmação de senha). Para o visitante não faz nada.
    'middleware' => ['web', 'throttle:password-reset', 'active'],

    // O limitador `login` é definido no FortifyServiceProvider.
    'limiters' => [
        'login' => 'login',
    ],

    'views' => true,

    'features' => [
        Features::resetPasswords(),
    ],

];
