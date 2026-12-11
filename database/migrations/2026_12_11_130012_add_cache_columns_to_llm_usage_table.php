<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Uso da IA com cache de prompt (PROJETO.md, 6.4 e F3-08). A F3-01 achou que a tabela não tinha onde guardar o cache,
     * e sem ele o custo sai errado: a Anthropic cobra a leitura de cache a ~0,1× da entrada e a escrita a ~1,25×.
     *
     * As quatro colunas de tokens **não se sobrepõem**, cada uma com a sua tarifa: `input_tokens` é só a entrada **sem
     * cache** (a tarifa cheia), `cache_read_tokens` o que veio do cache, `cache_write_tokens` o que foi gravado nele e
     * `output_tokens` a saída (pensamento incluso). A entrada total de uma chamada é a soma das três primeiras.
     *
     * O índice em `created_at` serve à soma do dia (teto diário) e do mês (/custo), que não filtram por usuário: o
     * índice `(telegram_user_id, created_at)` que já existia não ajuda nelas.
     */
    public function up(): void
    {
        Schema::table('llm_usage', function (Blueprint $table) {
            $table->unsignedInteger('cache_read_tokens')->default(0)->after('output_tokens');
            $table->unsignedInteger('cache_write_tokens')->default(0)->after('cache_read_tokens');

            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::table('llm_usage', function (Blueprint $table) {
            $table->dropIndex(['created_at']);
            $table->dropColumn(['cache_read_tokens', 'cache_write_tokens']);
        });
    }
};
