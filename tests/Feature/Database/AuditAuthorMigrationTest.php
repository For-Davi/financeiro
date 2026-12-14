<?php

namespace Tests\Feature\Database;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * F6-05: a ida e a volta da migration que dá autor do painel ao `audit_logs`. Mudança de estrutura no MySQL não
 * entra em transação, por isso aqui o banco de teste é recriado (`DatabaseMigrations`) em vez de desfeito.
 */
class AuditAuthorMigrationTest extends TestCase
{
    use DatabaseMigrations;

    private function migration(): object
    {
        return require database_path('migrations/2026_12_14_160000_add_panel_author_to_audit_logs_table.php');
    }

    public function test_a_volta_recusa_apagar_o_autor_de_linhas_do_painel(): void
    {
        $linha = AuditLog::factory()->panel(User::factory()->admin()->create())->create();

        $this->assertThrows(fn () => $this->migration()->down(), QueryException::class);

        $this->assertTrue(Schema::hasColumn('audit_logs', 'user_id'));
        $this->assertNotNull($linha->fresh()->user_id);

        // A limpeza do próprio teste desfaz as migrations, e esta só volta sem linhas do painel.
        AuditLog::query()->delete();
    }

    public function test_a_volta_e_a_ida_de_novo_sem_linhas_do_painel(): void
    {
        $doBot = AuditLog::factory()->create();

        $this->migration()->down();

        $this->assertFalse(Schema::hasColumn('audit_logs', 'user_id'));
        $this->assertNotNull($doBot->fresh());

        $this->migration()->up();

        $this->assertTrue(Schema::hasColumn('audit_logs', 'user_id'));
        $this->assertTrue(Schema::hasIndex('audit_logs', ['user_id', 'created_at']));
    }
}
