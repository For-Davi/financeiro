<?php

namespace Tests\Feature\Backup;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Backup\Concerns\FakesMysqldump;
use Tests\TestCase;

/** F4-04: o comando `db:backup` (opções, saída, código de retorno, retenção) e o agendamento diário. */
class BackupDatabaseCommandTest extends TestCase
{
    use FakesMysqldump;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpBackupDir();
        $this->travelTo(CarbonImmutable::parse('2026-12-11 03:00:00', config('app.timezone')));
    }

    protected function tearDown(): void
    {
        $this->tearDownBackupDir();

        parent::tearDown();
    }

    private function banco(): string
    {
        return (string) config('database.connections.'.config('database.default').'.database');
    }

    /** Cria backups antigos (só o nome importa), um por dia de `$de` a `$ate` de novembro/2026. */
    private function criarAntigos(int $de, int $ate): void
    {
        mkdir($this->backupDir, 0700, true);

        for ($dia = $de; $dia <= $ate; $dia++) {
            file_put_contents(sprintf('%s/%s-202611%02d-030000.sql.gz', $this->backupDir, $this->banco(), $dia), 'x');
        }
    }

    // ---------------------------------------------------------------------
    // o caminho feliz
    // ---------------------------------------------------------------------

    public function test_grava_o_backup_e_diz_o_nome_e_o_tamanho(): void
    {
        $this->fakeMysqldump();

        $this->artisan('db:backup', ['--dir' => $this->backupDir])
            ->expectsOutputToContain('Backup gravado: '.$this->banco().'-20261211-030000.sql.gz')
            ->expectsOutputToContain('Nenhum backup antigo para apagar.')
            ->assertSuccessful();

        $this->assertSame([$this->banco().'-20261211-030000.sql.gz'], $this->backupFiles());
    }

    public function test_sem_a_opcao_dir_usa_a_pasta_da_configuracao(): void
    {
        config(['financeiro.backup.dir' => $this->backupDir]);
        $this->fakeMysqldump();

        $this->artisan('db:backup')->assertSuccessful();

        $this->assertCount(1, $this->backupFiles());
    }

    public function test_com_o_mysqldump_de_verdade_o_comando_inteiro_funciona(): void
    {
        $this->artisan('db:backup', ['--dir' => $this->backupDir])->assertSuccessful();

        $arquivo = $this->backupDir.'/'.$this->banco().'-20261211-030000.sql.gz';

        $this->assertFileExists($arquivo);
        $this->assertStringContainsString('CREATE TABLE `movements`', $this->gunzip($arquivo));
    }

    // ---------------------------------------------------------------------
    // retenção
    // ---------------------------------------------------------------------

    public function test_depois_de_um_backup_novo_apaga_os_antigos_pela_retencao(): void
    {
        $this->criarAntigos(1, 20);
        $this->fakeMysqldump();

        $this->artisan('db:backup', ['--dir' => $this->backupDir, '--keep-last' => 3, '--keep-monthly' => 0])
            ->expectsOutputToContain('18 backup(s) antigo(s) apagado(s)')
            ->assertSuccessful();

        $this->assertEqualsCanonicalizing([
            $this->banco().'-20261211-030000.sql.gz',
            $this->banco().'-20261120-030000.sql.gz',
            $this->banco().'-20261119-030000.sql.gz',
        ], $this->backupFiles());
    }

    public function test_a_guarda_mensal_mantem_o_ultimo_de_novembro(): void
    {
        $this->criarAntigos(1, 20);
        $this->fakeMysqldump();

        // O de dezembro é o novo; com 1 mensal ficam ele (dezembro) e o último de novembro (20/11).
        $this->artisan('db:backup', ['--dir' => $this->backupDir, '--keep-last' => 1, '--keep-monthly' => 2])->assertSuccessful();

        $this->assertEqualsCanonicalizing([
            $this->banco().'-20261211-030000.sql.gz',
            $this->banco().'-20261120-030000.sql.gz',
        ], $this->backupFiles());
    }

    public function test_sem_apagar_quando_pedido(): void
    {
        $this->criarAntigos(1, 20);
        $this->fakeMysqldump();

        $this->artisan('db:backup', ['--dir' => $this->backupDir, '--keep-last' => 1, '--no-prune' => true])->assertSuccessful();

        $this->assertCount(21, $this->backupFiles());
    }

    public function test_a_retencao_padrao_vem_da_configuracao(): void
    {
        config(['financeiro.backup.keep_last' => 2, 'financeiro.backup.keep_monthly' => 0]);
        $this->criarAntigos(1, 5);
        $this->fakeMysqldump();

        $this->artisan('db:backup', ['--dir' => $this->backupDir])->assertSuccessful();

        $this->assertCount(2, $this->backupFiles());
    }

    // ---------------------------------------------------------------------
    // falhas
    // ---------------------------------------------------------------------

    public function test_falha_nao_apaga_nenhum_backup_antigo_e_vai_para_o_log_sem_a_senha(): void
    {
        config(['database.connections.mysql.password' => 'segredo-123']);
        $this->criarAntigos(1, 20);
        $this->fakeMysqldump('', 2, 'mysqldump: Got error: 1045: Access denied (using password: segredo-123)');
        Log::spy();

        $this->artisan('db:backup', ['--dir' => $this->backupDir, '--keep-last' => 1, '--keep-monthly' => 0])
            ->expectsOutputToContain('O mysqldump falhou (código 2)')
            ->assertFailed();

        $this->assertCount(20, $this->backupFiles(), 'sem backup novo, os antigos são tudo o que há');
        Log::shouldHaveReceived('error')
            ->once()
            ->withArgs(fn (string $mensagem, array $contexto): bool => $mensagem === 'backup.falhou'
                && str_contains($contexto['motivo'], 'código 2')
                && ! str_contains(json_encode($contexto), 'segredo-123'));
    }

    public function test_pasta_impossivel_de_criar_falha_com_mensagem_clara(): void
    {
        $this->fakeMysqldump();
        // Pasta que não dá para criar: o pai é um arquivo comum.
        mkdir($this->backupDir, 0700, true);
        file_put_contents($this->backupDir.'/arquivo', 'x');

        $this->artisan('db:backup', ['--dir' => $this->backupDir.'/arquivo/filha'])
            ->assertFailed();

        $this->assertSame(['arquivo'], $this->backupFiles());
    }

    public function test_erro_inesperado_e_reportado_sem_mostrar_detalhes_na_tela(): void
    {
        Exceptions::fake();
        // Uma exceção que o serviço não prevê (nem BackupFailedException nem tempo esgotado).
        Process::fake(fn () => new RuntimeException('detalhe-interno-secreto'));

        $this->artisan('db:backup', ['--dir' => $this->backupDir])
            ->expectsOutputToContain('erro inesperado')
            ->doesntExpectOutputToContain('detalhe-interno-secreto')
            ->assertFailed();

        Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'detalhe-interno-secreto');
    }

    public function test_pasta_dentro_do_projeto_e_recusada(): void
    {
        $this->fakeMysqldump();

        $this->artisan('db:backup', ['--dir' => base_path('database/backups-teste')])
            ->expectsOutputToContain('dentro do projeto')
            ->assertFailed();

        $this->assertDirectoryDoesNotExist(base_path('database/backups-teste'));
    }

    /** @return array<string, array{array<string, string>}> */
    public static function opcoesInvalidas(): array
    {
        return [
            '--keep-last 0' => [['--keep-last' => '0']],
            '--keep-last negativo' => [['--keep-last' => '-3']],
            '--keep-last texto' => [['--keep-last' => 'abc']],
            '--keep-last decimal' => [['--keep-last' => '2.5']],
            '--keep-monthly negativo' => [['--keep-monthly' => '-1']],
            '--keep-monthly texto' => [['--keep-monthly' => 'x']],
        ];
    }

    /** @param array<string, string> $opcoes */
    #[DataProvider('opcoesInvalidas')]
    public function test_opcao_invalida_falha_antes_de_fazer_qualquer_coisa(array $opcoes): void
    {
        $this->fakeMysqldump();

        $this->artisan('db:backup', ['--dir' => $this->backupDir, ...$opcoes])
            ->expectsOutputToContain('precisa ser um número inteiro')
            ->assertFailed();

        $this->assertSame([], $this->backupFiles());
        $this->assertNull($this->dumpCommand, 'o mysqldump nem foi chamado');
    }

    public function test_o_tamanho_sai_em_kb_ou_em_mb(): void
    {
        // Entre 1 KB e 1 MB: ~20 KB de dados que quase não comprimem.
        $miolo = '';

        for ($i = 0; $i < 4; $i++) {
            $miolo .= '-- '.base64_encode(random_bytes(3700))."\n";
        }

        $this->fakeMysqldump(str_replace("INSERT INTO `members` VALUES (1);\n", $miolo, $this->validDump()));

        $this->artisan('db:backup', ['--dir' => $this->backupDir])
            ->expectsOutputToContain(' KB).')
            ->assertSuccessful();

        $tamanho = (int) filesize($this->backupDir.'/'.$this->banco().'-20261211-030000.sql.gz');
        $this->assertGreaterThan(1024, $tamanho, 'o cenário precisa de um arquivo entre 1 KB e 1 MB');
        $this->assertLessThan(1024 * 1024, $tamanho);

        // Dados que quase não comprimem (aleatórios): o .gz passa de 1 MB.
        $grande = $this->validDump();
        $linhas = '';

        for ($i = 0; $i < 400; $i++) {
            $linhas .= '-- '.base64_encode(random_bytes(6000))."\n";
        }

        $this->backupDir .= '-grande';
        $this->fakeMysqldump(str_replace("INSERT INTO `members` VALUES (1);\n", $linhas, $grande));

        $this->artisan('db:backup', ['--dir' => $this->backupDir])
            ->expectsOutputToContain(' MB).')
            ->assertSuccessful();

        File::deleteDirectory($this->backupDir);
        $this->backupDir = substr($this->backupDir, 0, -7);
    }
}
