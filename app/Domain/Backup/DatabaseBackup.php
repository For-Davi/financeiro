<?php

namespace App\Domain\Backup;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;

/**
 * Backup do MySQL do bot (PROJETO.md, F4-04): `mysqldump` do banco da conexão padrão, comprimido em `banco-AAAAMMDD-HHMMSS.sql.gz`.
 *
 * O arquivo tem **dados reais** (nomes, valores), então:
 *  - a pasta é `0700` e os arquivos `0600`; se a pasta cair dentro do repositório (que é público), só é aceita sob `storage/`;
 *  - a **senha nunca vai na linha de comando** (apareceria no `ps`): vai num arquivo de opções temporário `0600`, apagado no fim;
 *  - o `mysqldump` grava num arquivo temporário e o backup só ganha o nome final depois de conferido (terminou com
 *    `-- Dump completed`, tem `CREATE TABLE`, e o `.gz` descomprime com o tamanho certo). Um backup pela metade não existe;
 *  - sobra de execução morta (`.tmp-*`, com dados e senha) com mais de 1 hora é apagada no início da próxima.
 *
 * Só **lê** o banco (`--single-transaction`: foto consistente sem travar o bot). Apagar os antigos é {@see prune()}, que o
 * comando só chama depois de um backup novo dar certo.
 */
final class DatabaseBackup
{
    private const TEMP_PREFIX = '.tmp-';

    private const STALE_TEMP_SECONDS = 3600;

    /** @var (Closure(string, string): void)|null */
    private readonly ?Closure $compressor;

    /**
     * @param  (callable(string, string): void)|null  $compressor  `(dump, destino)`: troca a compressão padrão. **Só para teste**:
     *                                                             o que ele grava ainda passa pela conferência do tamanho, e é assim
     *                                                             que se prova que um `.gz` truncado (disco cheio) não vira backup.
     */
    public function __construct(?callable $compressor = null)
    {
        $this->compressor = $compressor === null ? null : Closure::fromCallable($compressor);
    }

    /** @throws BackupFailedException */
    public function run(string $directory): BackupFile
    {
        $connection = $this->connection();
        $dir = $this->prepareDirectory($directory);
        $this->clearStaleTemps($dir);

        $final = $dir.'/'.BackupFile::nameFor($connection['database'], CarbonImmutable::now());

        if (file_exists($final)) {
            throw new BackupFailedException('Já existe um backup com este nome (o mesmo segundo): '.basename($final).'.');
        }

        $token = bin2hex(random_bytes(4));
        $plain = $dir.'/'.self::TEMP_PREFIX.$token.'.sql';
        $options = $dir.'/'.self::TEMP_PREFIX.$token.'.cnf';
        $partial = $dir.'/'.self::TEMP_PREFIX.$token.'.sql.gz';

        try {
            $this->createPrivateFile($plain);
            $this->writeOptionsFile($options, $connection);

            $this->dump($connection, $options, $plain);
            $this->assertTrailer($plain);
            $this->compressor !== null ? ($this->compressor)($plain, $partial) : $this->compress($plain, $partial);
            $this->assertCompressedMatches($partial, (int) filesize($plain));

            if (! rename($partial, $final)) {
                throw new BackupFailedException('Não consegui gravar o arquivo final do backup.');
            }
        } finally {
            foreach ([$plain, $options, $partial] as $temporary) {
                @unlink($temporary);
            }
        }

        $file = BackupFile::fromPath($final);

        if ($file === null) {
            throw new BackupFailedException('O nome do banco ('.$connection['database'].') não permite gerar um nome de backup válido.');
        }

        return $file;
    }

    /**
     * Apaga os backups **deste banco** que a {@see BackupRetention} dispensa. Só toca em arquivo com o nome de backup nosso.
     *
     * @return list<BackupFile> os apagados
     */
    public function prune(string $directory, int $keepLast, int $keepMonthly): array
    {
        $database = $this->connection()['database'];
        $dir = $this->prepareDirectory($directory);

        $files = array_values(array_filter(
            array_map(BackupFile::fromPath(...), glob($dir.'/*.sql.gz') ?: []),
            fn (?BackupFile $file): bool => $file !== null && $file->database === $database,
        ));

        $deleted = [];

        foreach (BackupRetention::toDelete($files, $keepLast, $keepMonthly) as $file) {
            if (@unlink($file->path)) {
                $deleted[] = $file;
            }
        }

        return $deleted;
    }

    /**
     * Os backups deste banco que existem na pasta, do mais novo ao mais antigo.
     *
     * @return list<BackupFile>
     */
    public function existing(string $directory): array
    {
        $database = $this->connection()['database'];
        $dir = $this->resolve($directory);

        $files = array_values(array_filter(
            array_map(BackupFile::fromPath(...), glob($dir.'/*.sql.gz') ?: []),
            fn (?BackupFile $file): bool => $file !== null && $file->database === $database,
        ));

        usort($files, fn (BackupFile $a, BackupFile $b): int => $b->at <=> $a->at);

        return $files;
    }

    /** @return array{driver: string, host: string, port: string, socket: string, database: string, username: string, password: string} */
    private function connection(): array
    {
        $name = (string) config('database.default');
        $config = (array) config("database.connections.{$name}");
        $driver = (string) ($config['driver'] ?? '');

        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            throw new BackupFailedException("O backup só funciona com MySQL (a conexão padrão usa «{$driver}»).");
        }

        $database = (string) ($config['database'] ?? '');

        if ($database === '') {
            throw new BackupFailedException('A conexão padrão não tem nome de banco (DB_DATABASE).');
        }

        return [
            'driver' => $driver,
            'host' => (string) ($config['host'] ?? '127.0.0.1'),
            'port' => (string) ($config['port'] ?? '3306'),
            'socket' => (string) ($config['unix_socket'] ?? ''),
            'database' => $database,
            'username' => (string) ($config['username'] ?? ''),
            'password' => (string) ($config['password'] ?? ''),
        ];
    }

    /** @param  array{driver: string, host: string, port: string, socket: string, database: string, username: string, password: string}  $connection */
    private function dump(array $connection, string $options, string $plain): void
    {
        $command = [
            (string) config('financeiro.backup.mysqldump', 'mysqldump'),
            '--defaults-extra-file='.$options, // tem de ser a 1ª opção
            '--single-transaction',
            '--quick',
            '--no-tablespaces',
            '--hex-blob',
            '--default-character-set=utf8mb4',
            '--result-file='.$plain,
        ];

        if ($connection['driver'] === 'mysql') {
            $command[] = '--set-gtid-purged=OFF'; // o MariaDB não conhece esta opção
        }

        $command[] = $connection['database'];

        try {
            $result = Process::timeout((int) config('financeiro.backup.timeout', 300))->run($command);
        } catch (ProcessTimedOutException) {
            throw new BackupFailedException('O mysqldump passou de '.(int) config('financeiro.backup.timeout', 300).' s e foi interrompido.');
        }

        if ($result->failed()) {
            $reason = $this->firstLine($result->errorOutput(), $connection['password']);

            throw new BackupFailedException('O mysqldump falhou (código '.$result->exitCode().')'.($reason !== '' ? ': '.$reason : '.'));
        }
    }

    /** O `mysqldump` termina o arquivo com `-- Dump completed`; sem isso o dump parou no meio. */
    private function assertTrailer(string $plain): void
    {
        $size = is_file($plain) ? (int) filesize($plain) : 0;

        if ($size === 0) {
            throw new BackupFailedException('O mysqldump não gravou nada.');
        }

        $handle = fopen($plain, 'rb');
        fseek($handle, max(0, $size - 512));
        $tail = (string) stream_get_contents($handle);
        fclose($handle);

        if (! str_contains($tail, '-- Dump completed')) {
            throw new BackupFailedException('O dump terminou sem o fim esperado («Dump completed»): o arquivo está incompleto.');
        }
    }

    /** Comprime linha a linha (sem carregar o dump na memória) e confere que o banco tinha tabelas. */
    private function compress(string $plain, string $partial): void
    {
        $this->createPrivateFile($partial);

        $in = fopen($plain, 'rb');
        $out = gzopen($partial, 'wb6');

        if ($in === false || $out === false) {
            throw new BackupFailedException('Não consegui abrir os arquivos para comprimir o backup.');
        }

        $tables = 0;

        while (($line = fgets($in)) !== false) {
            if (str_starts_with($line, 'CREATE TABLE')) {
                $tables++;
            }

            gzwrite($out, $line);
        }

        fclose($in);
        gzclose($out);

        if ($tables === 0) {
            throw new BackupFailedException('O dump não tem nenhuma tabela (o banco está vazio ou o nome está errado).');
        }
    }

    /** Descomprime tudo e compara o tamanho com o do dump: pega arquivo truncado ou corrompido. */
    private function assertCompressedMatches(string $partial, int $expectedBytes): void
    {
        $handle = gzopen($partial, 'rb');
        $bytes = 0;

        if ($handle !== false) {
            while (! gzeof($handle)) {
                $chunk = gzread($handle, 1 << 20);

                if ($chunk === false) {
                    $bytes = -1;
                    break;
                }

                $bytes += strlen($chunk);
            }

            gzclose($handle);
        }

        if ($bytes !== $expectedBytes) {
            throw new BackupFailedException('O arquivo comprimido não confere com o dump (esperado '.$expectedBytes.' bytes, lido '.$bytes.').');
        }
    }

    /**
     * Arquivo de opções do cliente MySQL, `0600`, com usuário e senha (a senha não vai na linha de comando).
     *
     * @param  array{driver: string, host: string, port: string, socket: string, database: string, username: string, password: string}  $connection
     */
    private function writeOptionsFile(string $path, array $connection): void
    {
        $this->createPrivateFile($path);

        $lines = ['[client]', 'user="'.$this->quote($connection['username']).'"', 'password="'.$this->quote($connection['password']).'"'];

        if ($connection['socket'] !== '') {
            $lines[] = 'socket="'.$this->quote($connection['socket']).'"';
        } else {
            $lines[] = 'host="'.$this->quote($connection['host']).'"';
            $lines[] = 'port='.(int) $connection['port'];
        }

        file_put_contents($path, implode("\n", $lines)."\n");
    }

    /** Escapa o valor para dentro das aspas de um arquivo de opções do MySQL (`\` e `"`); quebra de linha não cabe. */
    private function quote(string $value): string
    {
        if (preg_match('/[\r\n]/', $value) === 1) {
            throw new BackupFailedException('Um dado da conexão com o banco tem quebra de linha.');
        }

        return str_replace(['\\', '"'], ['\\\\', '\\"'], $value);
    }

    private function createPrivateFile(string $path): void
    {
        $previous = umask(0077);
        $created = touch($path);
        umask($previous);

        if (! $created || ! chmod($path, 0600)) {
            throw new BackupFailedException('Não consegui criar um arquivo temporário na pasta de backups.');
        }
    }

    /** Cria a pasta (`0700`) se preciso e recusa pasta dentro do repositório fora de `storage/`. */
    private function prepareDirectory(string $directory): string
    {
        $dir = $this->resolve($directory);

        $base = $this->resolve(base_path());
        $storage = $this->resolve(storage_path());

        if ($this->inside($dir, $base) && ! $this->inside($dir, $storage)) {
            throw new BackupFailedException('A pasta de backups ('.$dir.') está dentro do projeto, que é público. Use uma pasta em storage/ ou fora do projeto.');
        }

        if (! is_dir($dir)) {
            $previous = umask(0077);
            $created = mkdir($dir, 0700, true);
            umask($previous);

            if (! $created && ! is_dir($dir)) {
                throw new BackupFailedException('Não consegui criar a pasta de backups ('.$dir.').');
            }
        }

        // Quem cria a pasta já a deixa em 0700; uma pasta que já existia ganha o mesmo, porque os dados são reais.
        @chmod($dir, 0700);

        if (! is_writable($dir)) {
            throw new BackupFailedException('Sem permissão para gravar na pasta de backups ('.$dir.').');
        }

        return $dir;
    }

    /** Caminho absoluto normalizado (`..`, `.`, `//`), seguindo links simbólicos da parte que já existe. */
    private function resolve(string $path): string
    {
        if (! str_starts_with($path, '/')) {
            throw new BackupFailedException('A pasta de backups precisa ser um caminho absoluto (começa com «/»).');
        }

        $parts = [];

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                array_pop($parts);

                continue;
            }

            $parts[] = $segment;
        }

        $current = '/'.implode('/', $parts);
        $tail = [];

        while ($current !== '/' && ! file_exists($current)) {
            array_unshift($tail, basename($current));
            $current = dirname($current);
        }

        $real = realpath($current) ?: $current;

        return rtrim($real.'/'.implode('/', $tail), '/') ?: '/';
    }

    private function inside(string $path, string $root): bool
    {
        return $path === $root || str_starts_with($path, rtrim($root, '/').'/');
    }

    /** Apaga as sobras (`.tmp-*`) de uma execução morta: elas têm dados e senha. */
    private function clearStaleTemps(string $dir): void
    {
        foreach (glob($dir.'/'.self::TEMP_PREFIX.'*') ?: [] as $leftover) {
            if (is_file($leftover) && time() - (int) filemtime($leftover) > self::STALE_TEMP_SECONDS) {
                @unlink($leftover);
            }
        }
    }

    /** A 1ª linha do erro do mysqldump, sem a senha e com no máximo 300 caracteres. */
    private function firstLine(string $text, string $password): string
    {
        $line = trim(strtok(trim($text), "\n") ?: '');

        if ($password !== '') {
            $line = str_replace($password, '***', $line);
        }

        return mb_substr($line, 0, 300);
    }
}
