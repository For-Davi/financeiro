<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Uso da IA por chamada (PROJETO.md, seção 6.4): base do /custo e do teto diário
     * (FINANCEIRO_LLM_DAILY_BUDGET_USD). `cost_usd` é decimal (nunca float) com 6 casas, porque
     * uma chamada do Haiku custa frações de centavo. Só existe `created_at`, preenchido pelo
     * Eloquent (fuso do app), como em audit_logs. O nome da tabela é `llm_usage` (singular).
     */
    public function up(): void
    {
        Schema::create('llm_usage', function (Blueprint $table) {
            $table->id();
            $table->foreignId('telegram_user_id')->constrained('telegram_users')->restrictOnDelete();
            $table->string('model', 100);
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->decimal('cost_usd', 10, 6)->default(0);
            $table->timestamp('created_at');

            $table->index(['telegram_user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('llm_usage');
    }
};
