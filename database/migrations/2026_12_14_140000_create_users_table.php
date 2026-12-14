<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Quem entra no painel web (Fase 6; PROJETO.md, F6-02). Não confundir com `telegram_users`, que é o
     * registro de quem fala com o bot. Não há cadastro aberto: o primeiro administrador nasce do
     * `AdminUserSeeder` e os demais são criados por ele (F6-04).
     *
     * - `email`: único; a coleção do banco (utf8mb4_0900_ai_ci) já ignora maiúsculas, e o model grava em minúsculas.
     * - `role`: o mesmo enum do bot (`admin` faz tudo; `viewer` só consulta e exporta). Padrão `viewer`: na dúvida, o menor poder.
     * - `disabled_at`: usuário nunca é apagado, só desativado (decisão 4 da Fase 6). Preenchido = não entra mais.
     * - Sem `email_verified_at`: a verificação de e-mail está desligada (quem cria a conta é o administrador).
     */
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->enum('role', ['admin', 'viewer'])->default('viewer');
            $table->timestamp('disabled_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('users');
    }
};
