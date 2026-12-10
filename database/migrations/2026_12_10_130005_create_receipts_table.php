<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Recebimentos: dinheiro que o devedor pagou (PROJETO.md, seção 6.3).
     * `period` é a competência que o pagamento quita; `date_receipt`, o dia em que entrou.
     */
    public function up(): void
    {
        Schema::create('receipts', function (Blueprint $table) {
            $table->id();
            $table->decimal('value', 15, 2);
            $table->char('period', 7);
            $table->date('date_receipt')->nullable();
            $table->foreignId('member_id')->nullable()->constrained('members')->restrictOnDelete();
            $table->string('description', 255)->nullable();
            $table->softDeletes();
            $table->timestamps();

            $table->index(['member_id', 'period']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('receipts');
    }
};
