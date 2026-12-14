<?php

use Illuminate\Support\Facades\Route;

// Login, logout e redefinição de senha são rotas do Fortify (config/fortify.php).

Route::redirect('/', '/dashboard')->name('home');

Route::middleware('auth')->group(function () {
    Route::inertia('dashboard', 'dashboard')->name('dashboard');
});
