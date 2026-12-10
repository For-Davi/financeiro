<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Lançamentos: uma linha por parcela (PROJETO.md, seções 6.3 e 7).
     * `value` é sempre POR PARCELA. `period` (YYYY-MM) é a competência, não a data da compra.
     * `group_id` é nulo nas parcelas antigas do legado (anteriores a 2026-09-22).
     * Chaves estrangeiras anuláveis (o legado tem lançamentos sem origem/categoria) e RESTRICT.
     */
    public function up(): void
    {
        Schema::create('movements', function (Blueprint $table) {
            $table->id();
            $table->uuid('group_id')->nullable()->index();
            $table->decimal('value', 15, 2);
            $table->date('date_buy')->nullable();
            $table->char('period', 7);
            $table->foreignId('member_id')->nullable()->constrained('members')->restrictOnDelete();
            $table->foreignId('origin_id')->nullable()->constrained('origins')->restrictOnDelete();
            $table->foreignId('category_id')->nullable()->constrained('categories')->restrictOnDelete();
            $table->text('description')->nullable();
            $table->string('installment', 10)->nullable();
            $table->softDeletes();
            $table->timestamps();

            $table->index(['member_id', 'period']);
            $table->index(['origin_id', 'period']);
            $table->index('period');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('movements');
    }
};
