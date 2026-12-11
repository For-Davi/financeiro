<?php

namespace Tests\Feature\Backup;

use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

/**
 * F4-04: o agendamento diário do `db:backup` e a leitura das variáveis `FINANCEIRO_BACKUP_*` (`config/financeiro.php`).
 * Sem banco: cada caso troca o ambiente e **recria a aplicação** (o agendador e a configuração são lidos na partida).
 */
class BackupScheduleAndConfigTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $originais = [];

    protected function tearDown(): void
    {
        foreach ($this->originais as $nome => $valor) {
            $valor === false ? putenv($nome) : putenv("{$nome}={$valor}");
            unset($_ENV[$nome], $_SERVER[$nome]);
        }

        parent::tearDown();
    }

    private function ambiente(string $nome, ?string $valor): void
    {
        $this->originais[$nome] ??= getenv($nome);

        if ($valor === null) {
            putenv($nome);
            unset($_ENV[$nome], $_SERVER[$nome]);

            return;
        }

        putenv("{$nome}={$valor}");
        $_ENV[$nome] = $valor;
        $_SERVER[$nome] = $valor;
    }

    /** @return array<string, mixed> a seção `backup` lida de novo do arquivo de configuração, com o ambiente de agora */
    private function configuracao(): array
    {
        return (require config_path('financeiro.php'))['backup'];
    }

    private function eventoDoBackup(): object
    {
        $eventos = collect(app(Schedule::class)->events())
            ->filter(fn ($evento): bool => str_contains((string) $evento->command, 'db:backup'));

        $this->assertCount(1, $eventos, 'o backup é agendado uma vez só');

        return $eventos->first();
    }

    public function test_agendado_todo_dia_as_3_da_manha_sem_sobreposicao(): void
    {
        $evento = $this->eventoDoBackup();

        $this->assertSame('0 3 * * *', $evento->expression);
        $this->assertTrue($evento->withoutOverlapping);
        $this->assertSame(120, $evento->expiresAt, 'a trava expira em 2 h, não nas 24 h do padrão');
    }

    public function test_o_horario_do_agendamento_vem_da_configuracao(): void
    {
        $this->ambiente('FINANCEIRO_BACKUP_TIME', '04:30');
        $this->refreshApplication();

        $this->assertSame('30 4 * * *', $this->eventoDoBackup()->expression);
    }

    public function test_o_horario_so_vale_no_formato_hh_mm(): void
    {
        foreach (['25:00' => '03:00', '3:00' => '03:00', '03:60' => '03:00', 'abc' => '03:00', '' => '03:00', '23:59' => '23:59', '00:00' => '00:00', '04:30' => '04:30'] as $entrada => $esperado) {
            $this->ambiente('FINANCEIRO_BACKUP_TIME', $entrada);

            $this->assertSame($esperado, $this->configuracao()['time'], "FINANCEIRO_BACKUP_TIME={$entrada}");
        }
    }

    public function test_os_limites_tem_minimos_e_padroes(): void
    {
        foreach (['FINANCEIRO_BACKUP_KEEP_LAST', 'FINANCEIRO_BACKUP_KEEP_MONTHLY', 'FINANCEIRO_BACKUP_TIMEOUT', 'FINANCEIRO_BACKUP_DIR', 'FINANCEIRO_BACKUP_MYSQLDUMP'] as $nome) {
            $this->ambiente($nome, null);
        }

        $padrao = $this->configuracao();

        $this->assertSame(14, $padrao['keep_last']);
        $this->assertSame(6, $padrao['keep_monthly']);
        $this->assertSame(300, $padrao['timeout']);
        $this->assertSame('mysqldump', $padrao['mysqldump']);
        $this->assertSame(storage_path('backups/mysql'), $padrao['dir']);

        $this->ambiente('FINANCEIRO_BACKUP_KEEP_LAST', '0');
        $this->ambiente('FINANCEIRO_BACKUP_KEEP_MONTHLY', '-3');
        $this->ambiente('FINANCEIRO_BACKUP_TIMEOUT', '1');
        $this->ambiente('FINANCEIRO_BACKUP_DIR', '');

        $minimos = $this->configuracao();

        $this->assertSame(1, $minimos['keep_last'], 'o mais recente nunca é apagado');
        $this->assertSame(0, $minimos['keep_monthly']);
        $this->assertSame(10, $minimos['timeout']);
        $this->assertSame(storage_path('backups/mysql'), $minimos['dir'], 'pasta vazia volta para a padrão');

        $this->ambiente('FINANCEIRO_BACKUP_KEEP_LAST', '30');
        $this->ambiente('FINANCEIRO_BACKUP_KEEP_MONTHLY', '12');
        $this->ambiente('FINANCEIRO_BACKUP_DIR', '/dados/backups');

        $valores = $this->configuracao();

        $this->assertSame(30, $valores['keep_last']);
        $this->assertSame(12, $valores['keep_monthly']);
        $this->assertSame('/dados/backups', $valores['dir']);
    }

    public function test_a_pasta_padrao_e_a_do_storage_que_o_git_ignora(): void
    {
        $this->assertTrue(str_starts_with((string) config('financeiro.backup.dir'), storage_path('backups')));
    }
}
