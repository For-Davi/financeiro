<?php

namespace Tests\Feature\Panel;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Middleware\TrustHosts;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * O painel só atende pelo endereço do APP_URL (e pelo localhost): o link de redefinição de senha é montado com o
 * Host do pedido. O Laravel desliga o middleware em `local` e nos testes, então aqui o ambiente finge ser o servidor.
 */
class TrustedHostsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://painel.example.com']);
        $this->app['env'] = 'production';
    }

    protected function tearDown(): void
    {
        // A lista é estática no Symfony: sem limpar, valeria para os testes seguintes.
        Request::setTrustedHosts([]);
        $this->app['env'] = 'testing';

        parent::tearDown();
    }

    public function test_o_middleware_esta_ligado(): void
    {
        $this->assertTrue($this->app->make(Kernel::class)->hasMiddleware(TrustHosts::class));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function aceitos(): array
    {
        return [
            'o endereço do APP_URL' => ['painel.example.com'],
            'o mesmo em maiúsculas' => ['PAINEL.Example.com'],
            'localhost com porta (túnel)' => ['localhost:8799'],
            '127.0.0.1 com porta' => ['127.0.0.1:8765'],
        ];
    }

    #[DataProvider('aceitos')]
    public function test_atende_o_endereco_certo(string $host): void
    {
        $this->get("http://{$host}/up")->assertOk();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function recusados(): array
    {
        return [
            'outro site' => ['outro.example.org'],
            'subdomínio' => ['sub.painel.example.com'],
            'o endereço como prefixo' => ['painel.example.com.outro.org'],
            'o ponto não é curinga' => ['painelxexample.com'],
            'localhost como prefixo' => ['localhost.outro.org'],
        ];
    }

    #[DataProvider('recusados')]
    public function test_recusa_endereco_forjado(string $host): void
    {
        $this->get("http://{$host}/up")->assertClientError();
    }
}
