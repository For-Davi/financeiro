<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * 🔒 Conta desativada não usa o painel, nem com a sessão já aberta (ou com o cookie "lembrar de mim").
 *
 * O login já recusa conta desativada (`FortifyServiceProvider`); este middleware cobre quem foi desativado
 * DEPOIS de entrar: na próxima requisição a sessão é encerrada. Vai junto com `auth` em toda rota do painel.
 */
class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null && $user->isDisabled()) {
            Auth::guard()->logout();

            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->withErrors(['email' => __('auth.disabled')]);
        }

        return $next($request);
    }
}
