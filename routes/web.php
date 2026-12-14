<?php

use App\Http\Controllers\HistoryController;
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

    // Tela de usuários (F6-04): só o administrador. Um teste confere que TODA rota de `usuarios` tem `role:admin`.
    Route::middleware('role:admin')->prefix('usuarios')->name('users.')->group(function () {
        Route::get('/', [UserController::class, 'index'])->name('index');
        Route::post('/', [UserController::class, 'store'])->name('store');
        Route::put('{user}', [UserController::class, 'update'])->name('update');
        Route::post('{user}/desativar', [UserController::class, 'disable'])->name('disable');
        Route::post('{user}/reativar', [UserController::class, 'enable'])->name('enable');
    });
});
