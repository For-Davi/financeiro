<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Propostas aguardando clique (PROJETO.md, seções 4.2 e 6.4). A IA só propõe; o PHP grava
     * quando o admin confirma. `payload` já vem resolvido em IDs. A confirmação é idempotente
     * por transição de status (UPDATE ... WHERE status='pending' AND expires_at > now()).
     * O `id` é uuid porque vai dentro do callback_data (a:{uuid}:ok|no|ed, ≤ 64 bytes).
     */
    public function up(): void
    {
        Schema::create('pending_actions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('telegram_user_id')->constrained('telegram_users')->restrictOnDelete();
            $table->bigInteger('chat_id');
            $table->bigInteger('message_id')->nullable();
            $table->string('type', 50);
            $table->json('payload');
            $table->enum('status', ['pending', 'confirmed', 'cancelled', 'expired', 'failed'])->default('pending');
            $table->timestamp('expires_at');
            $table->timestamp('executed_at')->nullable();
            $table->json('result')->nullable();
            $table->timestamps();

            $table->index(['status', 'expires_at']);
            $table->index(['telegram_user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pending_actions');
    }
};
