<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Rastro de tudo que foi gravado e base do /desfazer (PROJETO.md, seção 6.4). Uma ação
     * confirmada pode gerar várias linhas (ex.: 12 parcelas) com o mesmo `pending_action_id`.
     * `before` é nulo na criação; `after` é nulo na exclusão. Só existe `created_at`: o log
     * nunca é editado. O valor vem do Eloquent (fuso do app), não de DEFAULT CURRENT_TIMESTAMP,
     * para não misturar o fuso do servidor MySQL com o da aplicação.
     */
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('telegram_user_id')->constrained('telegram_users')->restrictOnDelete();
            $table->foreignUuid('pending_action_id')->nullable()->constrained('pending_actions')->restrictOnDelete();
            $table->string('action', 50);
            $table->string('subject_type', 50);
            $table->unsignedBigInteger('subject_id');
            $table->uuid('group_id')->nullable()->index();
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->timestamp('created_at');

            $table->index(['subject_type', 'subject_id']);
            $table->index(['telegram_user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};
