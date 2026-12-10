<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Origens: cartão, banco ou lote (PROJETO.md, seção 6.3).
     * `payday` é o dia do mês (1–31) como número; no legado era string e ordenava "10" antes de "5".
     * `member_id` é o titular do cartão/conta.
     */
    public function up(): void
    {
        Schema::create('origins', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120)->index();
            // Lista fixa de propósito: uma migration não pode depender do enum da aplicação.
            $table->enum('kind', ['card', 'bank', 'batch', 'other'])->default('other');
            $table->unsignedTinyInteger('payday')->nullable();
            $table->foreignId('member_id')->nullable()->constrained('members')->restrictOnDelete();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('origins');
    }
};
