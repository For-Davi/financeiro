<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F6-03: tokens da redefinição de senha por e-mail.
 *
 * Uma linha por e-mail (a chave primária): pedir um link novo troca o token anterior, e e-mail sem conta
 * nunca ganha linha. O token é guardado com hash; o link que vai por e-mail é o único lugar com ele em claro.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('password_reset_tokens');
    }
};
