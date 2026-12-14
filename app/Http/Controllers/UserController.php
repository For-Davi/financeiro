<?php

namespace App\Http\Controllers;

use App\Actions\Users\CreateUser;
use App\Actions\Users\DisableUser;
use App\Actions\Users\EnableUser;
use App\Actions\Users\UpdateUser;
use App\Domain\Enums\Role;
use App\Http\Requests\Users\StoreUserRequest;
use App\Http\Requests\Users\UpdateUserRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Tela de usuários (F6-04), só para o administrador: o grupo de rotas em `routes/web.php` leva `role:admin`.
 * As regras (ninguém desativa a si mesmo nem o último administrador, senha nova encerra sessões) ficam nas
 * ações de `App\Actions\Users`; o controller só liga requisição, ação e aviso na tela.
 */
class UserController extends Controller
{
    public function index(Request $request): Response
    {
        $euMesmo = $request->user();
        $administradoresAtivos = User::query()->active()->where('role', Role::Admin)->count();

        // 🔒 Só o que a tela usa: nunca o model inteiro (nada de senha, `remember_token` ou campo novo por acidente).
        $usuarios = User::query()
            ->orderByRaw('disabled_at is not null')
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->map(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role->value,
                'disabled_at' => $user->disabled_at?->toIso8601String(),
                'created_at' => $user->created_at?->toIso8601String(),
                'is_me' => $user->is($euMesmo),
                'is_last_admin' => $administradoresAtivos === 1 && $user->isAdmin() && ! $user->isDisabled(),
            ])
            ->all();

        return Inertia::render('users/index', ['users' => $usuarios]);
    }

    public function store(StoreUserRequest $request, CreateUser $criar): RedirectResponse
    {
        $criar->handle($request->user(), $request->validated());

        return $this->voltar(__('users.created'));
    }

    public function update(UpdateUserRequest $request, User $user, UpdateUser $atualizar): RedirectResponse
    {
        // Quem troca a PRÓPRIA senha continua logado neste aparelho (as outras sessões dele caem).
        $manterSessao = $user->is($request->user()) ? $request->session()->getId() : null;

        $atualizar->handle($request->user(), $user, $request->validated(), $manterSessao);

        return $this->voltar(__('users.updated'));
    }

    public function disable(Request $request, User $user, DisableUser $desativar): RedirectResponse
    {
        $desativar->handle($request->user(), $user);

        return $this->voltar(__('users.disabled'));
    }

    public function enable(Request $request, User $user, EnableUser $reativar): RedirectResponse
    {
        $reativar->handle($request->user(), $user);

        return $this->voltar(__('users.enabled'));
    }

    private function voltar(string $mensagem): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $mensagem]);

        return to_route('users.index');
    }
}
