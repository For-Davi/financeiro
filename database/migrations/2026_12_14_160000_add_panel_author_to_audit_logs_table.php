<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * F6-05: a auditoria passa a ter dois tipos de autor. Quem gravou pelo bot é um `telegram_users.id`; quem gravou
     * pelo painel é um `users.id`. Cada linha tem exatamente um dos dois, e o banco garante isso (CHECK).
     */
    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->unsignedBigInteger('telegram_user_id')->nullable()->change();
            $table->foreignId('user_id')->nullable()->after('telegram_user_id')->constrained('users')->restrictOnDelete();
            $table->index(['user_id', 'created_at']);
        });

        DB::statement('ALTER TABLE audit_logs ADD CONSTRAINT audit_logs_um_autor_check CHECK ((telegram_user_id IS NULL) <> (user_id IS NULL))');
    }

    /**
     * Se já houver linha do painel, falha logo no primeiro passo e nada muda: o rastro (e o autor dele) não se perde.
     * A ordem importa, porque o MySQL não desfaz mudança de estrutura.
     */
    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->unsignedBigInteger('telegram_user_id')->nullable(false)->change();
        });

        DB::statement('ALTER TABLE audit_logs DROP CHECK audit_logs_um_autor_check');

        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->dropIndex(['user_id', 'created_at']);
            $table->dropColumn('user_id');
        });
    }
};
