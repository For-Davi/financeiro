<?php

use App\Http\Controllers\CategoryController;
use App\Http\Controllers\HistoryController;
use App\Http\Controllers\MemberController;
use App\Http\Controllers\OriginController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

// Login, logout e redefinição de senha são rotas do Fortify (config/fortify.php).

Route::redirect('/', '/dashboard')->name('home');

// 🔒 Toda rota do painel leva `auth` (logado) e `active` (conta não desativada). Rota só do administrador
// ganha também `role:admin`. Um teste confere que nenhuma rota com `auth` fica sem `active`.
Route::middleware(['auth', 'active'])->group(function () {
    Route::inertia('dashboard', 'dashboard')->name('dashboard');

    // Histórico (F6-05), só leitura e para os dois papéis (o das contas, só o administrador: veja o controller).
    Route::get('historico', [HistoryController::class, 'index'])->name('history.index');

    // Cadastros (F6-06): os dois papéis veem a lista; TODA rota que grava leva `role:admin` (um teste confere).
    // Nada é excluído, só arquivado.
    foreach ([
        'devedores' => ['members', MemberController::class, 'member'],
        'origens' => ['origins', OriginController::class, 'origin'],
        'categorias' => ['categories', CategoryController::class, 'category'],
    ] as $uri => [$nome, $controller, $parametro]) {
        Route::prefix($uri)->name($nome.'.')->group(function () use ($controller, $parametro) {
            Route::get('/', [$controller, 'index'])->name('index');

            Route::middleware('role:admin')->group(function () use ($controller, $parametro) {
                Route::post('/', [$controller, 'store'])->name('store');
                Route::put('{'.$parametro.'}', [$controller, 'update'])->name('update');
                Route::post('{'.$parametro.'}/arquivar', [$controller, 'archive'])->name('archive');
                Route::post('{'.$parametro.'}/desarquivar', [$controller, 'unarchive'])->name('unarchive');
            });
        });
    }

    // Tela de usuários (F6-04): só o administrador. Um teste confere que TODA rota de `usuarios` tem `role:admin`.
    Route::middleware('role:admin')->prefix('usuarios')->name('users.')->group(function () {
        Route::get('/', [UserController::class, 'index'])->name('index');
        Route::post('/', [UserController::class, 'store'])->name('store');
        Route::put('{user}', [UserController::class, 'update'])->name('update');
        Route::post('{user}/desativar', [UserController::class, 'disable'])->name('disable');
        Route::post('{user}/reativar', [UserController::class, 'enable'])->name('enable');
    });
});
