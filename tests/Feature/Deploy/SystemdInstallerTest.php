<?php

namespace Tests\Feature\Deploy;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * F4-05: o instalador dos serviços do systemd (`deploy/install-systemd.sh`) e os modelos de `deploy/systemd/`. O ensaio
 * (`--dry-run`) roda de verdade. A instalação e a remoção rodam com `sudo`, `systemctl`, `pgrep` e `sleep` FALSOS no PATH, que
 * só anotam o que foi chamado: o caminho todo é exercitado sem root e sem tocar em `/etc/systemd/system`. Instalar no systemd
 * de verdade continua sendo manual (README.md).
 */
class SystemdInstallerTest extends TestCase
{
    private string $out;

    /** @var list<string> pastas dos projetos de mentira, apagadas no fim */
    private array $falsos = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->out = storage_path('framework/testing/units-'.bin2hex(random_bytes(4)));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->out);

        foreach ($this->falsos as $pasta) {
            File::deleteDirectory($pasta);
        }

        parent::tearDown();
    }

    private function script(): string
    {
        return base_path('deploy/install-systemd.sh');
    }

    /**
     * Um projeto de mentira (o script calcula a pasta do projeto pelo próprio caminho): a cópia do instalador, os modelos, um
     * `artisan` e um `.env` vazios, e um `php` falso que responde ao que o instalador pergunta. `$sem` tira peças para provar
     * cada recusa.
     *
     * @param  list<string>  $sem  `env`, `artisan`, `template-bot`, `template-scheduler`
     * @param  array{versao_ok?: bool, sem_extensao?: string}  $php  o PHP falso diz ser 8.3.99 (ou 8.2.99 com `versao_ok` falso),
     *                                                               compara a versão pedida de verdade e diz que falta a extensão `sem_extensao`
     * @return array{dir: string, php: string}
     */
    private function projetoDeMentira(array $sem = [], array $php = [], string $nomeDaPasta = 'projeto'): array
    {
        $dir = storage_path('framework/testing/'.$nomeDaPasta.'-'.bin2hex(random_bytes(4)));
        mkdir($dir.'/deploy/systemd', 0755, true);

        copy($this->script(), $dir.'/deploy/install-systemd.sh');
        chmod($dir.'/deploy/install-systemd.sh', 0755);

        foreach (['bot', 'scheduler'] as $servico) {
            if (! in_array("template-{$servico}", $sem, true)) {
                copy(base_path("deploy/systemd/financeiro-{$servico}.service.template"), "{$dir}/deploy/systemd/financeiro-{$servico}.service.template");
            }
        }

        if (! in_array('artisan', $sem, true)) {
            touch($dir.'/artisan');
        }

        if (! in_array('env', $sem, true)) {
            touch($dir.'/.env');
        }

        [$versaoId, $versao] = ($php['versao_ok'] ?? true) ? [80399, '8.3.99'] : [80299, '8.2.99'];
        $semExtensao = $php['sem_extensao'] ?? null;

        // Compara o número que o instalador pede (`PHP_VERSION_ID >= 80300`) com o da versão falsa e só acusa a extensão que falta.
        $extensao = $semExtensao === null
            ? 'exit 0'
            : "case \"\$*\" in\n    *'\"{$semExtensao}\"'*) echo \"ERRO: falta a extensão PHP «{$semExtensao}»\" >&2; exit 1 ;;\n  esac\n  exit 0";

        file_put_contents($dir.'/php-falso', <<<SH
        #!/bin/sh
        case "\$*" in
          *PHP_VERSION_ID*)
            minimo=\$(printf '%s' "\$*" | sed 's/.*>= *\\([0-9][0-9]*\\).*/\\1/')
            [ {$versaoId} -ge "\$minimo" ] && exit 0
            exit 1 ;;
          *extension_loaded*)
          {$extensao} ;;
          *PHP_VERSION*) echo {$versao} ;;
        esac

        SH);
        chmod($dir.'/php-falso', 0755);

        $this->falsos[] = $dir;

        return ['dir' => $dir, 'php' => $dir.'/php-falso'];
    }

    /** @return ProcessResult */
    private function ensaioEm(array $projeto, array $args = ['--dry-run'])
    {
        return Process::env(['PHP_BIN' => $projeto['php']])->run(['bash', $projeto['dir'].'/deploy/install-systemd.sh', ...$args, '--out', $this->out]);
    }

    private function template(string $service): string
    {
        return (string) file_get_contents(base_path("deploy/systemd/{$service}.service.template"));
    }

    // ---------------------------------------------------------------------
    // os modelos
    // ---------------------------------------------------------------------

    public function test_o_instalador_existe_e_e_executavel(): void
    {
        $this->assertFileExists($this->script());
        $this->assertTrue(is_executable($this->script()));
    }

    public function test_cada_servico_roda_o_comando_certo_com_o_php_do_instalador(): void
    {
        $bot = $this->template('financeiro-bot');
        $agendador = $this->template('financeiro-scheduler');

        $this->assertStringContainsString("\nExecStart=@PHP@ artisan nutgram:run\n", $bot);
        $this->assertStringContainsString("\nExecStart=@PHP@ artisan schedule:work\n", $agendador);

        // O PHP nunca é escrito à mão: o /usr/bin/php desta máquina é o 8.2 e o do projeto é o 8.3.
        foreach ([$bot, $agendador] as $modelo) {
            $this->assertDoesNotMatchRegularExpression('#^ExecStart=/#m', $modelo);
            $this->assertStringContainsString("\nUser=@USER@\n", $modelo);
            $this->assertStringContainsString("\nWorkingDirectory=@PROJECT_DIR@\n", $modelo);
        }
    }

    public function test_os_dois_servicos_voltam_sozinhos_e_nunca_desistem(): void
    {
        foreach (['financeiro-bot', 'financeiro-scheduler'] as $servico) {
            $modelo = $this->template($servico);

            $this->assertStringContainsString("\nRestart=always\n", $modelo, $servico);
            $this->assertMatchesRegularExpression('/^RestartSec=[1-9]\d*$/m', $modelo, $servico);
            $this->assertStringContainsString("\nStartLimitIntervalSec=0\n", $modelo, $servico);
            $this->assertStringContainsString("\nWantedBy=multi-user.target\n", $modelo, $servico);
            $this->assertStringContainsString('mysql.service', $modelo, "{$servico} sobe depois do MySQL");
            $this->assertStringContainsString("\nNoNewPrivileges=true\n", $modelo, $servico);
        }
    }

    public function test_o_bot_espera_o_polling_e_a_mensagem_em_andamento_antes_do_kill(): void
    {
        preg_match('/^TimeoutStopSec=(\d+)$/m', $this->template('financeiro-bot'), $achou);

        // Long polling do Nutgram (10 s) + a espera da IA (FINANCEIRO_AGENT_TIMEOUT, padrão 60 s).
        $this->assertGreaterThanOrEqual(70, (int) ($achou[1] ?? 0));
        $this->assertStringContainsString("\nKillSignal=SIGTERM\n", $this->template('financeiro-bot'), 'o Nutgram só sai com graça no SIGTERM');
    }

    public function test_os_dois_servicos_esperam_a_rede_e_o_mysql_e_rodam_como_o_usuario_nao_como_root(): void
    {
        foreach (['financeiro-bot', 'financeiro-scheduler'] as $servico) {
            $modelo = $this->template($servico);

            // O bot fala com o Telegram e o agendador com o MySQL: sem a rede ou o banco de pé eles caem e ficam reiniciando.
            $this->assertStringContainsString("\nAfter=network-online.target mysql.service\n", $modelo, $servico);
            $this->assertStringContainsString("\nWants=network-online.target\n", $modelo, $servico);
            $this->assertStringContainsString("\nType=simple\n", $modelo, $servico);
            $this->assertStringContainsString("\nPrivateTmp=true\n", $modelo, $servico);
            $this->assertStringContainsString("\nKillSignal=SIGTERM\n", $modelo, $servico);
            $this->assertStringContainsString("\nUser=@USER@\n", $modelo, $servico);
            $this->assertDoesNotMatchRegularExpression('/^User=root$/m', $modelo, $servico);
        }
    }

    public function test_cada_servico_se_identifica_no_journal_pelo_proprio_nome(): void
    {
        // Sem isto as linhas dos dois apareceriam como "php" no journalctl e não dá para separar quem escreveu o quê.
        foreach (['financeiro-bot', 'financeiro-scheduler'] as $servico) {
            $this->assertStringContainsString("\nSyslogIdentifier={$servico}\n", $this->template($servico), $servico);
        }
    }

    public function test_o_agendador_tem_tempo_para_parar_mas_nao_prende_o_desligamento(): void
    {
        preg_match('/^TimeoutStopSec=(\d+)$/m', $this->template('financeiro-scheduler'), $achou);

        // 0 no systemd é "sem limite"; muito alto prende o shutdown do WSL. 10 a 120 s cobre uma tarefa curta e o backup.
        $this->assertGreaterThanOrEqual(10, (int) ($achou[1] ?? 0));
        $this->assertLessThanOrEqual(120, (int) ($achou[1] ?? 0));
    }

    public function test_os_modelos_nao_levam_segredo_nem_variavel_de_ambiente(): void
    {
        foreach (['financeiro-bot', 'financeiro-scheduler'] as $servico) {
            $modelo = $this->template($servico);

            $this->assertDoesNotMatchRegularExpression('/^(Environment|EnvironmentFile|PassEnvironment)=/mi', $modelo, 'quem manda é o .env do projeto');
            $this->assertDoesNotMatchRegularExpression('/(token|api[_-]?key|password|senha|secret)\s*=/i', $modelo);
        }
    }

    // ---------------------------------------------------------------------
    // o ensaio do instalador (sem sudo, sem instalar nada)
    // ---------------------------------------------------------------------

    public function test_ensaio_gera_os_dois_arquivos_com_usuario_pasta_e_php_reais(): void
    {
        if (! is_file(base_path('.env'))) {
            $this->markTestSkipped('o instalador exige o .env do projeto (README.md, "Primeira instalação").');
        }

        $resultado = Process::run(['bash', $this->script(), '--dry-run', '--out', $this->out]);

        $this->assertTrue($resultado->successful(), $resultado->errorOutput().$resultado->output());
        $this->assertStringContainsString('nenhum sudo foi usado', $resultado->output());

        $php = (string) realpath(trim((string) shell_exec('command -v php')));

        foreach (['financeiro-bot' => 'nutgram:run', 'financeiro-scheduler' => 'schedule:work'] as $servico => $comando) {
            $arquivo = "{$this->out}/{$servico}.service";
            $this->assertFileExists($arquivo);

            $texto = (string) file_get_contents($arquivo);

            $this->assertDoesNotMatchRegularExpression('/@[A-Z_]+@/', $texto, 'nenhum marcador sobra');
            $this->assertStringContainsString('User='.trim((string) shell_exec('id -un')), $texto);
            $this->assertStringContainsString('WorkingDirectory='.base_path(), $texto);
            $this->assertStringContainsString("ExecStart={$php} artisan {$comando}", $texto);
        }
    }

    public function test_ensaio_recusa_um_php_que_nao_serve(): void
    {
        if (! is_file(base_path('.env'))) {
            $this->markTestSkipped('o instalador exige o .env do projeto.');
        }

        // /bin/false sai com erro em qualquer `php -r`: faz as vezes de um PHP velho ou quebrado.
        $resultado = Process::env(['PHP_BIN' => '/bin/false'])->run(['bash', $this->script(), '--dry-run', '--out', $this->out]);

        $this->assertSame(1, $resultado->exitCode());
        $this->assertStringContainsString('exige 8.3 ou mais', $resultado->errorOutput());
        $this->assertFileDoesNotExist("{$this->out}/financeiro-bot.service");
    }

    public function test_projeto_de_mentira_com_php_que_serve_gera_os_arquivos_com_os_caminhos_dele(): void
    {
        $projeto = $this->projetoDeMentira();

        $resultado = $this->ensaioEm($projeto);

        $this->assertTrue($resultado->successful(), $resultado->errorOutput().$resultado->output());
        $this->assertStringContainsString('Projeto:  '.$projeto['dir'], $resultado->output());
        $this->assertStringContainsString('PHP:      '.$projeto['php'].' (8.3.99)', $resultado->output());

        $bot = (string) file_get_contents("{$this->out}/financeiro-bot.service");
        $agendador = (string) file_get_contents("{$this->out}/financeiro-scheduler.service");

        $this->assertStringContainsString('WorkingDirectory='.$projeto['dir']."\n", $bot);
        $this->assertStringContainsString('ExecStart='.$projeto['php']." artisan nutgram:run\n", $bot);
        $this->assertStringContainsString('ExecStart='.$projeto['php']." artisan schedule:work\n", $agendador);
        $this->assertStringContainsString('User='.trim((string) shell_exec('id -un'))."\n", $agendador);
    }

    /** @return array<string, array{list<string>, string}> */
    public static function pecasQueFaltam(): array
    {
        return [
            'sem .env' => [['env'], '.env'],
            'sem artisan' => [['artisan'], 'artisan'],
            'sem o modelo do bot' => [['template-bot'], 'financeiro-bot.service.template'],
            'sem o modelo do agendador' => [['template-scheduler'], 'financeiro-scheduler.service.template'],
        ];
    }

    /** @param list<string> $sem */
    #[DataProvider('pecasQueFaltam')]
    public function test_falta_de_uma_peca_do_projeto_e_recusada_com_o_nome_dela(array $sem, string $citado): void
    {
        $resultado = $this->ensaioEm($this->projetoDeMentira($sem));

        $this->assertSame(1, $resultado->exitCode());
        $this->assertStringContainsString($citado, $resultado->errorOutput());
        $this->assertFileDoesNotExist("{$this->out}/financeiro-bot.service", 'nada é gerado quando falta algo');
    }

    public function test_php_velho_e_recusado_com_o_motivo_e_o_8_3_passa(): void
    {
        // O PHP falso se diz 8.2.99 e compara o número que o instalador pede: se o mínimo caísse para 8.2, ele passaria.
        $velho = $this->ensaioEm($this->projetoDeMentira(php: ['versao_ok' => false]));

        $this->assertSame(1, $velho->exitCode());
        $this->assertStringContainsString('o PHP 8.2.99', $velho->errorOutput());
        $this->assertStringContainsString('exige 8.3 ou mais', $velho->errorOutput());
        $this->assertFileDoesNotExist("{$this->out}/financeiro-bot.service");

        $this->assertTrue($this->ensaioEm($this->projetoDeMentira())->successful(), 'o 8.3.99 serve');
    }

    /** @return array<string, array{string}> */
    public static function extensoesExigidas(): array
    {
        return [
            'pcntl (o Nutgram sai com graça no SIGTERM)' => ['pcntl'],
            'pdo_mysql' => ['pdo_mysql'],
            'mbstring' => ['mbstring'],
            'bcmath (o dinheiro)' => ['bcmath'],
        ];
    }

    #[DataProvider('extensoesExigidas')]
    public function test_php_sem_uma_extensao_exigida_e_recusado_com_o_nome_dela(string $extensao): void
    {
        $resultado = $this->ensaioEm($this->projetoDeMentira(php: ['sem_extensao' => $extensao]));

        $this->assertSame(1, $resultado->exitCode());
        $this->assertStringContainsString("falta a extensão PHP «{$extensao}»", $resultado->errorOutput());
        $this->assertFileDoesNotExist("{$this->out}/financeiro-bot.service");
    }

    public function test_com_um_php_de_verdade_sem_as_extensoes_o_instalador_recusa(): void
    {
        // O PHP falso não executa o código que o instalador manda (só responde): aqui roda o PHP real. Com `-n` ele ignora o
        // php.ini e perde as extensões que vêm como módulo (pcntl, pdo_mysql, mbstring...).
        $php = (string) realpath(trim((string) shell_exec('command -v php')));
        $temTudoSemIni = Process::run([$php, '-n', '-r', 'foreach (["pcntl", "pdo_mysql", "mbstring", "bcmath"] as $e) { if (! extension_loaded($e)) { exit(1); } }'])->successful();

        if ($temTudoSemIni) {
            $this->markTestSkipped('este PHP traz as quatro extensões embutidas: não dá para simular a falta com -n.');
        }

        $projeto = $this->projetoDeMentira();
        $semIni = $projeto['dir'].'/php-sem-ini';
        file_put_contents($semIni, "#!/bin/sh\nexec {$php} -n \"\$@\"\n");
        chmod($semIni, 0755);

        $resultado = $this->ensaioEm(['dir' => $projeto['dir'], 'php' => $semIni]);

        $this->assertSame(1, $resultado->exitCode());
        $this->assertMatchesRegularExpression('/falta a extensão PHP «(pcntl|pdo_mysql|mbstring|bcmath)»/', $resultado->errorOutput());
        $this->assertFileDoesNotExist("{$this->out}/financeiro-bot.service");
    }

    public function test_sem_php_no_path_e_sem_php_bin_o_instalador_recusa_e_diz_como_informar(): void
    {
        $projeto = $this->projetoDeMentira();

        // Um PATH que só tem o que o instalador usa antes de procurar o PHP (`id` e `dirname`): `php` não existe nele.
        $bin = storage_path('framework/testing/sem-php-'.bin2hex(random_bytes(4)));
        mkdir($bin, 0755, true);
        $this->falsos[] = $bin;

        foreach (['id', 'dirname'] as $comando) {
            symlink(trim((string) shell_exec("command -v {$comando}")), "{$bin}/{$comando}");
        }

        $resultado = Process::env(['PHP_BIN' => '', 'PATH' => $bin])
            ->run([trim((string) shell_exec('command -v bash')), $projeto['dir'].'/deploy/install-systemd.sh', '--dry-run', '--out', $this->out]);

        $this->assertSame(1, $resultado->exitCode());
        $this->assertStringContainsString('não achei o php no PATH', $resultado->errorOutput());
        $this->assertStringContainsString('PHP_BIN=', $resultado->errorOutput());
    }

    public function test_php_que_nao_e_executavel_e_recusado(): void
    {
        $projeto = $this->projetoDeMentira();
        $semPermissao = $projeto['dir'].'/php-sem-permissao';
        file_put_contents($semPermissao, "#!/bin/sh\nexit 0\n");
        chmod($semPermissao, 0644);

        $resultado = $this->ensaioEm(['dir' => $projeto['dir'], 'php' => $semPermissao]);

        $this->assertSame(1, $resultado->exitCode());
        $this->assertStringContainsString('não é executável', $resultado->errorOutput());
        $this->assertFileDoesNotExist("{$this->out}/financeiro-bot.service");
    }

    public function test_modelo_que_o_systemd_analyze_reprova_e_recusado(): void
    {
        if (trim((string) shell_exec('command -v systemd-analyze')) === '') {
            $this->markTestSkipped('sem o systemd-analyze nesta máquina o instalador só avisa (e não confere).');
        }

        $projeto = $this->projetoDeMentira();
        $modelo = $projeto['dir'].'/deploy/systemd/financeiro-bot.service.template';
        file_put_contents($modelo, str_replace('Type=simple', "Type=simple\nDiretivaQueNaoExiste=1", (string) file_get_contents($modelo)));

        $resultado = $this->ensaioEm($projeto);

        $this->assertSame(1, $resultado->exitCode());
        $this->assertStringContainsString('systemd-analyze achou problema', $resultado->errorOutput());
        $this->assertStringContainsString('DiretivaQueNaoExiste', $resultado->errorOutput());
    }

    public function test_ensaio_diz_que_conferiu_com_o_systemd_analyze(): void
    {
        if (trim((string) shell_exec('command -v systemd-analyze')) === '') {
            $this->markTestSkipped('sem o systemd-analyze nesta máquina o instalador só avisa.');
        }

        $resultado = $this->ensaioEm($this->projetoDeMentira());

        $this->assertTrue($resultado->successful(), $resultado->errorOutput());
        $this->assertStringContainsString('conferidos com o systemd-analyze', $resultado->output());
    }

    // ---------------------------------------------------------------------
    // a instalação e a remoção (com sudo, systemctl, pgrep e sleep falsos)
    // ---------------------------------------------------------------------

    /**
     * Comandos falsos que só anotam a chamada em `$log`: o caminho da instalação de verdade roda inteiro, sem root. O `sudo`
     * falso NÃO executa o que recebe (nunca copia nada para `/etc/systemd/system`).
     *
     * @return array{bin: string, log: string}
     */
    private function comandosFalsos(): array
    {
        $bin = storage_path('framework/testing/falsos-'.bin2hex(random_bytes(4)));
        mkdir($bin, 0755, true);
        $this->falsos[] = $bin;

        $comandos = [
            'sudo' => "echo \"sudo \$*\" >> \"\$FAKE_LOG\"\nexit 0",
            // `is-active --quiet` diz se o serviço do bot já roda (FAKE_BOT_ACTIVE=0 sim, 1 não); o outro `is-active` imprime o estado.
            'systemctl' => "echo \"systemctl \$*\" >> \"\$FAKE_LOG\"\nif [ \"\$1 \$2\" = 'is-active --quiet' ]; then exit \"\${FAKE_BOT_ACTIVE:-1}\"; fi\necho active",
            'pgrep' => "echo \"pgrep \$*\" >> \"\$FAKE_LOG\"\nif [ -n \"\$FAKE_PGREP_PID\" ]; then echo \"\$FAKE_PGREP_PID\"; exit 0; fi\nexit 1",
            'sleep' => 'exit 0',
        ];

        foreach ($comandos as $nome => $corpo) {
            file_put_contents("{$bin}/{$nome}", "#!/bin/sh\n{$corpo}\n");
            chmod("{$bin}/{$nome}", 0755);
        }

        return ['bin' => $bin, 'log' => $bin.'/chamadas.log'];
    }

    /**
     * @param  array{dir: string, php: string}  $projeto
     * @param  array{bin: string, log: string}  $falsos
     * @param  list<string>  $args
     * @return ProcessResult
     */
    private function instalarEm(array $projeto, array $falsos, array $args = [], string $pidDeOutroBot = '', bool $botJaRoda = false)
    {
        return Process::env([
            'PHP_BIN' => $projeto['php'],
            'PATH' => $falsos['bin'].':'.getenv('PATH'),
            'FAKE_LOG' => $falsos['log'],
            'FAKE_PGREP_PID' => $pidDeOutroBot,
            'FAKE_BOT_ACTIVE' => $botJaRoda ? '0' : '1',
        ])->run(['bash', $projeto['dir'].'/deploy/install-systemd.sh', ...$args, '--out', $this->out]);
    }

    /**
     * @param  array{bin: string, log: string}  $falsos
     * @return list<string>
     */
    private function chamadas(array $falsos, string $prefixo = ''): array
    {
        if (! is_file($falsos['log'])) {
            return [];
        }

        $linhas = array_values(array_filter(explode("\n", (string) file_get_contents($falsos['log']))));

        return array_values(array_filter($linhas, fn (string $linha): bool => str_starts_with($linha, $prefixo)));
    }

    public function test_instalacao_copia_recarrega_habilita_e_inicia_o_agendador_antes_do_bot(): void
    {
        $falsos = $this->comandosFalsos();

        $resultado = $this->instalarEm($this->projetoDeMentira(), $falsos);

        $this->assertTrue($resultado->successful(), $resultado->errorOutput().$resultado->output());

        $unidades = '/etc/systemd/system';

        $this->assertSame([
            "sudo install -m 0644 -o root -g root {$this->out}/financeiro-bot.service {$unidades}/financeiro-bot.service",
            "sudo install -m 0644 -o root -g root {$this->out}/financeiro-scheduler.service {$unidades}/financeiro-scheduler.service",
            'sudo systemctl daemon-reload',
            'sudo systemctl enable financeiro-bot financeiro-scheduler',
            'sudo systemctl restart financeiro-scheduler',
            'sudo systemctl restart financeiro-bot',
        ], $this->chamadas($falsos, 'sudo'));

        $this->assertMatchesRegularExpression('/^financeiro-bot\s+active$/m', $resultado->output());
        $this->assertMatchesRegularExpression('/^financeiro-scheduler\s+active$/m', $resultado->output());
        $this->assertStringContainsString('vai pedir a senha do sudo', $resultado->output());
    }

    public function test_no_start_instala_e_habilita_mas_nao_inicia_nada(): void
    {
        $falsos = $this->comandosFalsos();

        $resultado = $this->instalarEm($this->projetoDeMentira(), $falsos, ['--no-start']);

        $this->assertTrue($resultado->successful(), $resultado->errorOutput().$resultado->output());

        $sudo = $this->chamadas($falsos, 'sudo');

        $this->assertContains('sudo systemctl daemon-reload', $sudo);
        $this->assertContains('sudo systemctl enable financeiro-bot financeiro-scheduler', $sudo);
        $this->assertSame([], array_values(array_filter($sudo, fn (string $c): bool => str_contains($c, 'restart') || str_contains($c, ' start'))));
        $this->assertStringContainsString('não iniciado (--no-start)', $resultado->output());
    }

    public function test_com_outro_nutgram_run_fora_do_systemd_o_bot_nao_e_iniciado_mas_o_agendador_sim(): void
    {
        $falsos = $this->comandosFalsos();
        $usuario = trim((string) shell_exec('id -un'));

        $resultado = $this->instalarEm($this->projetoDeMentira(), $falsos, pidDeOutroBot: '4242');

        $this->assertTrue($resultado->successful(), $resultado->errorOutput().$resultado->output());
        $this->assertStringContainsString('pid 4242', $resultado->errorOutput());
        $this->assertStringContainsString('fora do systemd', $resultado->errorOutput());
        $this->assertStringContainsString('sudo systemctl start financeiro-bot', $resultado->errorOutput());

        // Só procura os processos do próprio usuário (o de outra pessoa na máquina não é problema dele).
        $this->assertSame(["pgrep -u {$usuario} -f artisan nutgram:run"], $this->chamadas($falsos, 'pgrep'));

        $sudo = $this->chamadas($falsos, 'sudo');

        $this->assertContains('sudo systemctl restart financeiro-scheduler', $sudo);
        $this->assertNotContains('sudo systemctl restart financeiro-bot', $sudo, 'dois bots no mesmo token brigam (409)');
        $this->assertContains('sudo systemctl enable financeiro-bot financeiro-scheduler', $sudo, 'mesmo assim fica habilitado no boot');
    }

    public function test_se_o_servico_do_bot_ja_roda_ele_e_reiniciado_sem_procurar_outro_bot(): void
    {
        $falsos = $this->comandosFalsos();

        $resultado = $this->instalarEm($this->projetoDeMentira(), $falsos, pidDeOutroBot: '4242', botJaRoda: true);

        $this->assertTrue($resultado->successful(), $resultado->errorOutput().$resultado->output());
        $this->assertSame([], $this->chamadas($falsos, 'pgrep'), 'o nutgram:run do próprio serviço não conta como "outro"');
        $this->assertContains('sudo systemctl restart financeiro-bot', $this->chamadas($falsos, 'sudo'));
        $this->assertStringNotContainsString('fora do systemd', $resultado->errorOutput());
    }

    public function test_remocao_para_desabilita_apaga_os_dois_arquivos_e_recarrega(): void
    {
        $falsos = $this->comandosFalsos();

        $resultado = $this->instalarEm($this->projetoDeMentira(), $falsos, ['--uninstall']);

        $this->assertTrue($resultado->successful(), $resultado->errorOutput().$resultado->output());

        $this->assertSame([
            'sudo systemctl disable --now financeiro-bot',
            'sudo rm -f /etc/systemd/system/financeiro-bot.service',
            'sudo systemctl disable --now financeiro-scheduler',
            'sudo rm -f /etc/systemd/system/financeiro-scheduler.service',
            'sudo systemctl daemon-reload',
        ], $this->chamadas($falsos, 'sudo'));

        $this->assertStringContainsString('o projeto e o banco não foram tocados', $resultado->output());
    }

    public function test_caminho_com_espaco_e_recusado_porque_o_systemd_leria_errado(): void
    {
        $resultado = $this->ensaioEm($this->projetoDeMentira(nomeDaPasta: 'com espaco'));

        $this->assertSame(1, $resultado->exitCode());
        $this->assertStringContainsString('tem espaço ou símbolo', $resultado->errorOutput());
    }

    public function test_marcador_que_sobra_no_modelo_e_recusado(): void
    {
        $projeto = $this->projetoDeMentira();
        $modelo = $projeto['dir'].'/deploy/systemd/financeiro-bot.service.template';
        file_put_contents($modelo, str_replace('User=@USER@', "User=@USER@\nGroup=@GRUPO@", (string) file_get_contents($modelo)));

        $resultado = $this->ensaioEm($projeto);

        $this->assertSame(1, $resultado->exitCode());
        $this->assertStringContainsString('sobrou um marcador', $resultado->errorOutput());
    }

    public function test_ensaio_cria_a_pasta_de_saida_que_nao_existe(): void
    {
        $this->assertDirectoryDoesNotExist($this->out);

        $this->ensaioEm($this->projetoDeMentira());

        $this->assertDirectoryExists($this->out);
    }

    public function test_opcao_desconhecida_e_ajuda(): void
    {
        $errada = Process::run(['bash', $this->script(), '--instalar-tudo']);

        $this->assertSame(2, $errada->exitCode());
        $this->assertStringContainsString('opção desconhecida', $errada->errorOutput());

        $ajuda = Process::run(['bash', $this->script(), '--help']);

        $this->assertSame(0, $ajuda->exitCode());

        foreach (['--dry-run', '--no-start', '--uninstall', '--out'] as $opcao) {
            $this->assertStringContainsString($opcao, $ajuda->output());
        }
    }

    public function test_out_sem_pasta_e_erro_de_uso(): void
    {
        $resultado = Process::run(['bash', $this->script(), '--out']);

        $this->assertSame(2, $resultado->exitCode());
        $this->assertStringContainsString('--out precisa de uma pasta', $resultado->errorOutput());
    }
}
