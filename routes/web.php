<?php

use Illuminate\Support\Facades\Route;

// Login, logout e redefinição de senha são rotas do Fortify (config/fortify.php).

Route::redirect('/', '/dashboard')->name('home');

// 🔒 Toda rota do painel leva `auth` (logado) e `active` (conta não desativada). Rota só do administrador
// ganha também `role:admin` (F6-04 em diante). Um teste confere que nenhuma rota com `auth` fica sem `active`.
Route::middleware(['auth', 'active'])->group(function () {
    Route::inertia('dashboard', 'dashboard')->name('dashboard');
});
