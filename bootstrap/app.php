<?php

use App\Http\Middleware\EnsureUserHasRole;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // O cookie da barra lateral é escrito pelo navegador (não criptografado).
        $middleware->encryptCookies(except: ['sidebar_state']);

        $middleware->web(append: [
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        // `active` (conta não desativada) acompanha `auth` em toda rota do painel; `role:admin` barra por papel (F6-02).
        $middleware->alias([
            'active' => EnsureUserIsActive::class,
            'role' => EnsureUserHasRole::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // 🔒 Estourou o limite de tentativas (login, pedido do link de redefinição, gravação da senha nova): em vez da
        // página crua de erro 429, a mesma tela com o aviso no campo do e-mail (é o que o Fortify faz com o limitador
        // dele, que o `throttle:login` substitui). Qualquer outra rota segue com o 429 de sempre.
        $exceptions->render(function (ThrottleRequestsException $e, Request $request) {
            [$volta, $mensagem] = match (true) {
                $request->routeIs('login.store') => [redirect()->route('login'), 'auth.throttle'],
                $request->routeIs('password.email', 'password.update') => [back(), 'passwords.limite'],
                default => [null, null],
            };

            if ($volta === null) {
                return null;
            }

            $segundos = max(1, (int) ($e->getHeaders()['Retry-After'] ?? 60));

            return $volta->withErrors([
                'email' => __($mensagem, ['seconds' => $segundos, 'minutes' => (int) ceil($segundos / 60)]),
            ]);
        });

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
