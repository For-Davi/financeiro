<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Memória curta da conversa com o agente (PROJETO.md, 8.1 e F3-07): **um turno por linha**, com a frase da pessoa e a
     * resposta que ela recebeu. Duas colunas na mesma linha garantem que o histórico alterna usuário e assistente e que
     * a janela ("últimos N turnos") conta turnos, não mensagens soltas.
     *
     * Não usa as tabelas `agent_conversations*` do `laravel/ai`: elas guardam o prompt inteiro (com o bloco de contexto
     * automático, que mudaria a cada turno) e os resultados das tools. Aqui só entra texto da conversa. A tabela é
     * podada a cada gravação (por quantidade e por idade), então não cresce.
     */
    public function up(): void
    {
        Schema::create('conversation_turns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('telegram_user_id')->constrained('telegram_users')->restrictOnDelete();
            $table->bigInteger('chat_id');
            $table->text('user_text');
            $table->text('assistant_text');
            $table->timestamp('created_at');

            $table->index(['telegram_user_id', 'chat_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_turns');
    }
};
