<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Perfil de quem fala com o bot (PROJETO.md, seção 6.4). É só REGISTRO: a autoridade
     * sobre quem pode falar e com que papel é o .env (config/financeiro.php), nunca esta tabela.
     * `telegram_id` é o from.id numérico (cabe em bigint; nunca o username, que muda).
     */
    public function up(): void
    {
        Schema::create('telegram_users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('telegram_id')->unique();
            $table->string('name')->nullable();
            $table->string('username', 64)->nullable();
            $table->string('phone', 32)->nullable();
            $table->timestamp('phone_verified_at')->nullable();
            $table->enum('role', ['admin', 'viewer']);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_users');
    }
};
