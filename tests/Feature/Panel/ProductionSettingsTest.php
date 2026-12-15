<?php

namespace Tests\Feature\Panel;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\TestCase;

/**
 * F6-10: fora do desenvolvimento o debug fica desligado e os cookies só viajam por HTTPS. Os arquivos de `config` são
 * avaliados de novo com as variáveis controladas pelo teste, para não depender do `.env` de quem roda.
 */
class ProductionSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const VARIAVEIS = ['APP_ENV', 'APP_DEBUG', 'SESSION_SECURE_COOKIE'];

    /** @var array<string, array{0: array<string, mixed>, 1: array<string, mixed>, 2: string|false}> */
    private array $guardado = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::VARIAVEIS as $nome) {
            $this->guardado[$nome] = [
                array_intersect_key($_ENV, [$nome => true]),
                array_intersect_key($_SERVER, [$nome => true]),
                getenv($nome),
            ];
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->guardado as $nome => [$env, $server, $processo]) {
            unset($_ENV[$nome], $_SERVER[$nome]);
            $_ENV += $env;
            $_SERVER += $server;
            putenv($processo === false ? $nome : "{$nome}={$processo}");
        }

        parent::tearDown();
    }

    /**
     * @param  array<string, string>  $variaveis  só estas existem; as outras três ficam sem valor
     * @return array<string, mixed>
     */
    private function avaliar(string $arquivo, array $variaveis): array
    {
        foreach (self::VARIAVEIS as $nome) {
            unset($_ENV[$nome], $_SERVER[$nome]);
            putenv($nome);
        }

        foreach ($variaveis as $nome => $valor) {
            $_ENV[$nome] = $_SERVER[$nome] = $valor;
            putenv("{$nome}={$valor}");
        }

        return require config_path($arquivo);
    }

    public function test_fora_do_desenvolvimento_o_debug_fica_desligado_mesmo_que_o_env_peca(): void
    {
        foreach (['production', 'staging', 'prod'] as $ambiente) {
            $this->assertFalse($this->avaliar('app.php', ['APP_ENV' => $ambiente, 'APP_DEBUG' => 'true'])['debug'], $ambiente);
        }

        // Sem APP_ENV o sistema se considera em produção.
        $this->assertFalse($this->avaliar('app.php', ['APP_DEBUG' => 'true'])['debug']);
    }

    public function test_no_desenvolvimento_o_debug_obedece_o_env(): void
    {
        foreach (['local', 'testing'] as $ambiente) {
            $this->assertTrue($this->avaliar('app.php', ['APP_ENV' => $ambiente, 'APP_DEBUG' => 'true'])['debug'], $ambiente);
            $this->assertFalse($this->avaliar('app.php', ['APP_ENV' => $ambiente, 'APP_DEBUG' => 'false'])['debug'], $ambiente);
            $this->assertFalse($this->avaliar('app.php', ['APP_ENV' => $ambiente])['debug'], $ambiente);
        }
    }

    public function test_fora_do_desenvolvimento_o_cookie_e_so_https_sem_precisar_pedir(): void
    {
        foreach (['production', 'staging'] as $ambiente) {
            $this->assertTrue($this->avaliar('session.php', ['APP_ENV' => $ambiente])['secure'], $ambiente);
        }

        $this->assertTrue($this->avaliar('session.php', [])['secure']);

        // No desenvolvimento fica automático (segue o pedido): http://localhost continua entrando.
        foreach (['local', 'testing'] as $ambiente) {
            $this->assertNull($this->avaliar('session.php', ['APP_ENV' => $ambiente])['secure'], $ambiente);
        }
    }

    public function test_o_env_pode_mandar_no_cookie(): void
    {
        $this->assertFalse($this->avaliar('session.php', ['APP_ENV' => 'production', 'SESSION_SECURE_COOKIE' => 'false'])['secure']);
        $this->assertTrue($this->avaliar('session.php', ['APP_ENV' => 'local', 'SESSION_SECURE_COOKIE' => 'true'])['secure']);
    }

    /** O que o navegador recebe de fato, com o cookie seguro ligado: inclusive o "lembrar de mim". */
    public function test_os_cookies_saem_protegidos(): void
    {
        $this->withoutVite();
        config(['session.driver' => 'database', 'session.secure' => true]);

        $user = User::factory()->viewer()->create(['password' => 'Senha-bem-forte-123']);

        $resposta = $this->post('/login', ['email' => $user->email, 'password' => 'Senha-bem-forte-123', 'remember' => 'on']);
        $resposta->assertRedirect('/dashboard');

        $cookies = collect($resposta->headers->getCookies())->keyBy(fn (Cookie $cookie) => $cookie->getName());
        $lembrar = $cookies->first(fn (Cookie $cookie) => str_starts_with($cookie->getName(), 'remember_web_'));

        $this->assertNotNull($lembrar, 'O "lembrar de mim" devia ter vindo.');

        foreach ([$cookies->get(config('session.cookie')), $lembrar] as $cookie) {
            $this->assertNotNull($cookie);
            $this->assertTrue($cookie->isSecure(), $cookie->getName());
            $this->assertTrue($cookie->isHttpOnly(), $cookie->getName());
            $this->assertSame('lax', $cookie->getSameSite(), $cookie->getName());
        }

        // O de CSRF o navegador precisa ler, mas também só viaja por HTTPS.
        $this->assertTrue($cookies->get('XSRF-TOKEN')?->isSecure());
    }
}
