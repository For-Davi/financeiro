<?php

namespace App\Http\Middleware;

use App\Domain\Enums\Role;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 🔒 Barra por papel: `role:admin` deixa passar só o administrador; `role:admin,viewer` aceita os dois.
 *
 * Papel escrito errado na rota (`role:adimin`) é erro de programação e estoura na hora, em vez de liberar
 * ou bloquear tudo sem ninguém perceber. Sem usuário, manda para o login; com o papel errado, 403.
 */
class EnsureUserHasRole
{
    public function handle(Request $request, Closure $next, string ...$papeis): Response
    {
        $permitidos = array_map(fn (string $papel): Role => Role::from($papel), $papeis);

        $user = $request->user();

        if ($user === null) {
            throw new AuthenticationException;
        }

        abort_unless(in_array($user->role, $permitidos, true), 403);

        return $next($request);
    }
}
