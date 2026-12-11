<?php

namespace Tests\Feature\Backup;

use App\Domain\Backup\BackupFailedException;
use App\Domain\Backup\DatabaseBackup;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimeout;
use Symfony\Component\Process\Process as SymfonyProcess;
use Tests\Feature\Backup\Concerns\FakesMysqldump;
use Tests\TestCase;

/**
 * F4-04: o serviço do backup ({@see DatabaseBackup}). Um teste roda o `mysqldump` **de verdade** contra o banco de teste
 * (`financeiro_test`, só dados fictícios); os de falha usam um `mysqldump` falso para forçar cada erro.
 */
class DatabaseBackupTest extends TestCase
{
    use FakesMysqldump;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpBackupDir();
        $this->travelTo(CarbonImmutable::parse('2026-12-11 03:07:09', config('app.timezone')));
    }

    protected function tearDown(): void
    {
        $this->tearDownBackupDir();

        parent::tearDown();
    }

    private function servico(): DatabaseBackup
    {
        return app(DatabaseBackup::class);
    }

    private function banco(): string
    {
        return (string) config('database.connections.'.config('database.default').'.database');
    }

    // ---------------------------------------------------------------------
    // com o mysqldump de verdade
    // ---------------------------------------------------------------------

    public function test_o_mysqldump_de_verdade_gera_um_backup_que_restaura_a_estrutura(): void
    {
        $arquivo = $this->servico()->run($this->backupDir);

        $this->assertSame($this->banco().'-20261211-030709.sql.gz', $arquivo->name());
        $this->assertFileExists($arquivo->path);
        $this->assertGreaterThan(1_000, $arquivo->size);

        $sql = $this->gunzip($arquivo->path);

        foreach (['members', 'movements', 'receipts', 'origins', 'categories', 'pending_actions', 'audit_logs', 'llm_usage', 'conversation_turns', 'migrations'] as $tabela) {
            $this->assertStringContainsString("CREATE TABLE `{$tabela}`", $sql, "a tabela {$tabela} tem de estar no backup");
        }

        $this->assertStringContainsString('INSERT INTO `migrations`', $sql, 'os dados também vão, não só a estrutura');
        $this->assertStringContainsString('-- Dump completed', substr($sql, -300));
        $this->assertStringContainsString('utf8mb4', $sql);
    }

    public function test_so_o_backup_final_fica_na_pasta_com_as_permissoes_fechadas(): void
    {
        $arquivo = $this->servico()->run($this->backupDir);

        $this->assertSame([$arquivo->name()], $this->backupFiles(), 'nenhum .tmp-* sobra');
        $this->assertSame(0700, fileperms($this->backupDir) & 0777);
        $this->assertSame(0600, fileperms($arquivo->path) & 0777);
    }

    // ---------------------------------------------------------------------
    // a senha e a linha de comando
    // ---------------------------------------------------------------------

    public function test_a_senha_vai_num_arquivo_fechado_e_nunca_na_linha_de_comando(): void
    {
        config(['database.connections.mysql.password' => 'se"nha\\com aspas']);
        $this->fakeMysqldump();

        $this->servico()->run($this->backupDir);

        $this->assertNotNull($this->dumpCommand);
        $this->assertSame('mysqldump', $this->dumpCommand[0]);
        $this->assertStringStartsWith('--defaults-extra-file=', $this->dumpCommand[1], 'tem de ser a 1ª opção');
        $this->assertStringNotContainsString('se"nha', implode(' ', $this->dumpCommand));
        $this->assertStringNotContainsString('--password', implode(' ', $this->dumpCommand));
        $this->assertSame($this->banco(), end($this->dumpCommand));

        $this->assertSame(0600, $this->optionsMode, 'o arquivo de opções é só do dono');
        $this->assertStringContainsString('[client]', (string) $this->optionsContent);
        $this->assertStringContainsString('user="'.config('database.connections.mysql.username').'"', (string) $this->optionsContent);
        $this->assertStringContainsString('password="se\\"nha\\\\com aspas"', (string) $this->optionsContent, 'aspas e barra escapadas');

        $this->assertFileDoesNotExist((string) $this->argument('--defaults-extra-file='), 'o arquivo de opções é apagado no fim');
    }

    public function test_opcoes_do_dump_consistente_sem_travar_o_bot(): void
    {
        $this->fakeMysqldump();

        $this->servico()->run($this->backupDir);

        foreach (['--single-transaction', '--quick', '--no-tablespaces', '--hex-blob', '--default-character-set=utf8mb4', '--set-gtid-purged=OFF'] as $opcao) {
            $this->assertContains($opcao, $this->dumpCommand, $opcao);
        }
    }

    public function test_mariadb_nao_recebe_a_opcao_de_gtid(): void
    {
        config(['database.connections.mysql.driver' => 'mariadb']);
        $this->fakeMysqldump();

        $this->servico()->run($this->backupDir);

        $this->assertNotContains('--set-gtid-purged=OFF', $this->dumpCommand);
    }

    public function test_conexao_por_socket_nao_manda_host_nem_porta(): void
    {
        config(['database.connections.mysql.unix_socket' => '/var/run/mysqld/mysqld.sock']);
        $this->fakeMysqldump();

        $this->servico()->run($this->backupDir);

        $this->assertStringContainsString('socket="/var/run/mysqld/mysqld.sock"', (string) $this->optionsContent);
        $this->assertStringNotContainsString('host=', (string) $this->optionsContent);
    }

    public function test_o_binario_do_mysqldump_vem_da_configuracao(): void
    {
        config(['financeiro.backup.mysqldump' => '/opt/mysql/bin/mysqldump']);
        $this->fakeMysqldump();

        $this->servico()->run($this->backupDir);

        $this->assertSame('/opt/mysql/bin/mysqldump', $this->dumpCommand[0]);
    }

    // ---------------------------------------------------------------------
    // falhas: nada fica pela metade
    // ---------------------------------------------------------------------

    public function test_mysqldump_que_falha_vira_erro_sem_a_senha_e_sem_arquivo_nenhum(): void
    {
        config(['database.connections.mysql.password' => 'segredo-123']);
        $this->fakeMysqldump('', 2, "mysqldump: Got error: 1045: Access denied for user 'x'@'localhost' (using password: segredo-123)\noutra linha");

        try {
            $this->servico()->run($this->backupDir);
            $this->fail('devia falhar');
        } catch (BackupFailedException $e) {
            $this->assertStringContainsString('código 2', $e->getMessage());
            $this->assertStringContainsString('Access denied', $e->getMessage());
            $this->assertStringNotContainsString('segredo-123', $e->getMessage());
            $this->assertStringNotContainsString('outra linha', $e->getMessage(), 'só a 1ª linha do erro');
        }

        $this->assertSame([], $this->backupFiles(), 'nem o dump, nem o arquivo de opções, nem o final');
    }

    public function test_dump_que_para_no_meio_nao_vira_backup(): void
    {
        $this->fakeMysqldump("CREATE TABLE `members` (\n  `id` bigint\n);\nINSERT INTO `members` VALUES (1),(2");

        $this->expectException(BackupFailedException::class);
        $this->expectExceptionMessage('incompleto');

        try {
            $this->servico()->run($this->backupDir);
        } finally {
            $this->assertSame([], $this->backupFiles());
        }
    }

    public function test_dump_sem_tabelas_nao_vira_backup(): void
    {
        $this->fakeMysqldump("-- MySQL dump 10.13\n-- Dump completed on 2026-12-11  3:00:00\n");

        $this->expectException(BackupFailedException::class);
        $this->expectExceptionMessage('nenhuma tabela');

        try {
            $this->servico()->run($this->backupDir);
        } finally {
            $this->assertSame([], $this->backupFiles());
        }
    }

    public function test_mysqldump_que_diz_ok_mas_nao_grava_nada_nao_vira_backup(): void
    {
        $this->fakeMysqldump('');

        $this->expectException(BackupFailedException::class);
        $this->expectExceptionMessage('não gravou nada');

        try {
            $this->servico()->run($this->backupDir);
        } finally {
            $this->assertSame([], $this->backupFiles());
        }
    }

    public function test_mysqldump_que_passa_do_tempo_vira_erro_claro(): void
    {
        config(['financeiro.backup.timeout' => 45]);

        Process::fake(fn () => new ProcessTimedOutException(
            new SymfonyTimeout(new SymfonyProcess(['mysqldump']), SymfonyTimeout::TYPE_GENERAL),
            Process::result(),
        ));

        $this->expectException(BackupFailedException::class);
        $this->expectExceptionMessage('passou de 45 s');

        try {
            $this->servico()->run($this->backupDir);
        } finally {
            $this->assertSame([], $this->backupFiles());
        }
    }

    public function test_gz_truncado_por_disco_cheio_nao_vira_backup(): void
    {
        $this->fakeMysqldump();

        // Simula a compressão que parou no meio: o .gz sai sem o final, e a conferência do tamanho pega.
        $servico = new DatabaseBackup(function (string $dump, string $destino): void {
            file_put_contents($destino, substr((string) gzencode((string) file_get_contents($dump)), 0, -12));
        });

        try {
            $servico->run($this->backupDir);
            $this->fail('devia recusar o .gz truncado');
        } catch (BackupFailedException $e) {
            $this->assertStringContainsString('não confere com o dump', $e->getMessage());
        }

        $this->assertSame([], $this->backupFiles());
    }

    public function test_compressao_trocada_que_grava_certo_vira_backup(): void
    {
        $this->fakeMysqldump();

        $servico = new DatabaseBackup(function (string $dump, string $destino): void {
            file_put_contents($destino, gzencode((string) file_get_contents($dump)));
        });

        $arquivo = $servico->run($this->backupDir);

        $this->assertSame($this->validDump(), $this->gunzip($arquivo->path));
    }

    public function test_so_funciona_com_mysql(): void
    {
        // Só o driver da conexão muda (trocar a conexão padrão quebraria a limpeza do RefreshDatabase).
        config(['database.connections.mysql.driver' => 'pgsql']);

        $this->expectException(BackupFailedException::class);
        $this->expectExceptionMessage('só funciona com MySQL');

        $this->servico()->run($this->backupDir);
    }

    public function test_conexao_sem_nome_de_banco_e_recusada(): void
    {
        config(['database.connections.mysql.database' => '']);
        $this->fakeMysqldump();

        $this->expectException(BackupFailedException::class);
        $this->expectExceptionMessage('não tem nome de banco');

        $this->servico()->run($this->backupDir);
    }

    public function test_dois_backups_no_mesmo_segundo_nao_se_sobrescrevem(): void
    {
        $this->fakeMysqldump();

        $primeiro = $this->servico()->run($this->backupDir);

        try {
            $this->servico()->run($this->backupDir);
            $this->fail('devia recusar');
        } catch (BackupFailedException $e) {
            $this->assertStringContainsString('Já existe', $e->getMessage());
        }

        $this->assertSame([$primeiro->name()], $this->backupFiles());
    }

    public function test_o_tempo_limite_do_mysqldump_vem_da_configuracao(): void
    {
        config(['financeiro.backup.timeout' => 77]);
        $this->fakeMysqldump();

        $this->servico()->run($this->backupDir);

        $this->assertSame(77, $this->dumpTimeout);
    }

    public function test_erro_comprido_do_mysqldump_e_cortado_em_300_caracteres(): void
    {
        $this->fakeMysqldump('', 1, str_repeat('é', 500)."\nsegunda linha");

        try {
            $this->servico()->run($this->backupDir);
            $this->fail('devia falhar');
        } catch (BackupFailedException $e) {
            $this->assertSame('O mysqldump falhou (código 1): '.str_repeat('é', 300), $e->getMessage());
        }
    }

    public function test_senha_com_quebra_de_linha_nao_cabe_no_arquivo_de_opcoes_e_e_recusada(): void
    {
        config(['database.connections.mysql.password' => "abc\ndef"]);
        $this->fakeMysqldump();

        try {
            $this->servico()->run($this->backupDir);
            $this->fail('devia recusar');
        } catch (BackupFailedException $e) {
            $this->assertStringContainsString('quebra de linha', $e->getMessage());
            $this->assertStringNotContainsString('abc', $e->getMessage());
        }

        $this->assertNull($this->dumpCommand, 'o mysqldump nem foi chamado');
        $this->assertSame([], $this->backupFiles());
    }

    public function test_sem_mysqldump_instalado_o_erro_e_claro(): void
    {
        config(['financeiro.backup.mysqldump' => '/nao/existe/mysqldump']);

        $this->expectException(BackupFailedException::class);
        $this->expectExceptionMessage('O mysqldump falhou');

        try {
            $this->servico()->run($this->backupDir);
        } finally {
            $this->assertSame([], $this->backupFiles());
        }
    }

    // ---------------------------------------------------------------------
    // a pasta
    // ---------------------------------------------------------------------

    public function test_pasta_dentro_do_projeto_fora_do_storage_e_recusada_e_nao_e_criada(): void
    {
        foreach ([base_path('database/backups-teste'), base_path('app'), base_path(), storage_path('../app/Backups'), base_path('storage/../database/x')] as $pasta) {
            try {
                $this->servico()->run($pasta);
                $this->fail("devia recusar {$pasta}");
            } catch (BackupFailedException $e) {
                $this->assertStringContainsString('dentro do projeto', $e->getMessage(), $pasta);
            }
        }

        $this->assertDirectoryDoesNotExist(base_path('database/backups-teste'));
        $this->assertDirectoryDoesNotExist(base_path('app/Backups'));
    }

    public function test_pasta_relativa_e_recusada(): void
    {
        $this->expectException(BackupFailedException::class);
        $this->expectExceptionMessage('caminho absoluto');

        $this->servico()->run('storage/backups/x');
    }

    public function test_pasta_fora_do_projeto_vale(): void
    {
        $fora = sys_get_temp_dir().'/financeiro-backup-teste-'.bin2hex(random_bytes(4));
        $this->fakeMysqldump();

        try {
            $arquivo = $this->servico()->run($fora);

            $this->assertFileExists($arquivo->path);
            $this->assertSame(0700, fileperms($fora) & 0777);
        } finally {
            File::deleteDirectory($fora);
        }
    }

    public function test_pasta_irma_do_projeto_com_nome_parecido_nao_e_confundida_com_ele(): void
    {
        // /…/financeiro-backup-xxxx começa com o caminho do projeto (/…/financeiro) mas está FORA dele.
        $irma = base_path().'-backup-'.bin2hex(random_bytes(4));
        $this->fakeMysqldump();

        try {
            $arquivo = $this->servico()->run($irma);

            $this->assertFileExists($arquivo->path);
        } finally {
            File::deleteDirectory($irma);
        }
    }

    public function test_pasta_que_ja_existia_aberta_demais_e_fechada(): void
    {
        mkdir($this->backupDir, 0755, true);
        chmod($this->backupDir, 0755);
        $this->fakeMysqldump();

        $this->servico()->run($this->backupDir);

        $this->assertSame(0700, fileperms($this->backupDir) & 0777);
    }

    public function test_sobra_antiga_de_execucao_morta_e_apagada_e_a_recente_fica(): void
    {
        mkdir($this->backupDir, 0700, true);
        $velha = $this->backupDir.'/.tmp-dead0001.sql';
        $velhaOpcoes = $this->backupDir.'/.tmp-dead0001.cnf';
        $recente = $this->backupDir.'/.tmp-live0002.cnf';

        foreach ([$velha, $velhaOpcoes, $recente] as $arquivo) {
            file_put_contents($arquivo, 'x');
        }

        // Um backup de verdade (e um arquivo qualquer) com mais de 1 hora não é sobra: nunca é apagado pela limpeza.
        $antigo = $this->banco().'-20261101-030000.sql.gz';
        file_put_contents($this->backupDir.'/'.$antigo, 'x');
        file_put_contents($this->backupDir.'/notas.txt', 'x');

        foreach ([$velha, $velhaOpcoes, $this->backupDir.'/'.$antigo, $this->backupDir.'/notas.txt'] as $arquivo) {
            touch($arquivo, time() - 7200);
        }

        $this->fakeMysqldump();

        $arquivo = $this->servico()->run($this->backupDir);

        $this->assertEqualsCanonicalizing([$arquivo->name(), '.tmp-live0002.cnf', $antigo, 'notas.txt'], $this->backupFiles());
    }

    // ---------------------------------------------------------------------
    // apagar os antigos e listar
    // ---------------------------------------------------------------------

    /** @param list<string> $nomes */
    private function criar(array $nomes): void
    {
        if (! is_dir($this->backupDir)) {
            mkdir($this->backupDir, 0700, true);
        }

        foreach ($nomes as $nome) {
            file_put_contents($this->backupDir.'/'.$nome, 'x');
        }
    }

    public function test_apagar_so_toca_nos_backups_deste_banco_e_com_o_nome_certo(): void
    {
        $banco = $this->banco();
        $this->criar([
            "{$banco}-20261201-030000.sql.gz", "{$banco}-20261202-030000.sql.gz", "{$banco}-20261203-030000.sql.gz", "{$banco}-20261204-030000.sql.gz",
            'outro_banco-20261201-030000.sql.gz', 'outro_banco-20261202-030000.sql.gz',
            "{$banco}-lixo.sql.gz", 'notas.txt', "{$banco}-20261201-030000.sql",
        ]);

        $apagados = $this->servico()->prune($this->backupDir, 2, 0);

        $this->assertSame(["{$banco}-20261202-030000.sql.gz", "{$banco}-20261201-030000.sql.gz"], array_map(fn ($f): string => $f->name(), $apagados));
        $this->assertEqualsCanonicalizing([
            "{$banco}-20261203-030000.sql.gz", "{$banco}-20261204-030000.sql.gz",
            'outro_banco-20261201-030000.sql.gz', 'outro_banco-20261202-030000.sql.gz',
            "{$banco}-lixo.sql.gz", 'notas.txt', "{$banco}-20261201-030000.sql",
        ], $this->backupFiles());
    }

    public function test_listar_traz_do_mais_novo_ao_mais_antigo_so_deste_banco(): void
    {
        $banco = $this->banco();
        $this->criar(["{$banco}-20261201-030000.sql.gz", "{$banco}-20261203-030000.sql.gz", "{$banco}-20261202-030000.sql.gz", 'outro-20261204-030000.sql.gz', 'notas.txt']);

        $this->assertSame(
            ["{$banco}-20261203-030000.sql.gz", "{$banco}-20261202-030000.sql.gz", "{$banco}-20261201-030000.sql.gz"],
            array_map(fn ($f): string => $f->name(), $this->servico()->existing($this->backupDir)),
        );
    }

    public function test_listar_pasta_que_nao_existe_devolve_lista_vazia_e_nao_cria_a_pasta(): void
    {
        $this->assertSame([], $this->servico()->existing($this->backupDir));
        $this->assertDirectoryDoesNotExist($this->backupDir);
    }
}
