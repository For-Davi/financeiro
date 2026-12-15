<?php

namespace Tests\Feature\Panel;

use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use App\Models\Receipt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as Rota;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * F6-10: o mapa de quem pode o quê, com TODAS as rotas registradas (as do projeto e as que os pacotes criam sozinhos).
 * Rota nova sem lugar numa das listas quebra o primeiro teste: é a hora de decidir quem pode usá-la.
 */
class RouteAccessTest extends TestCase
{
    use RefreshDatabase;

    /** Abertas a quem não entrou. */
    private const PUBLICAS = [
        'home', 'up', 'login', 'login.store', 'password.request', 'password.reset', 'password.email', 'password.update',
    ];

    /** Do Fortify, para qualquer conta ativa: sair e confirmar a própria senha. Não mexem em dado do painel. */
    private const DA_SESSAO = ['logout', 'password.confirm', 'password.confirm.store', 'password.confirmation'];

    /** Só leitura, para os dois papéis. */
    private const LEITURA = [
        'dashboard', 'reports.download', 'history.index', 'members.index', 'origins.index', 'categories.index',
        'movements.index', 'receipts.index',
    ];

    private const SO_DO_ADMINISTRADOR = [
        'members.store', 'members.update', 'members.archive', 'members.unarchive',
        'origins.store', 'origins.update', 'origins.archive', 'origins.unarchive',
        'categories.store', 'categories.update', 'categories.archive', 'categories.unarchive',
        'movements.store', 'movements.update', 'movements.destroy',
        'receipts.store', 'receipts.update', 'receipts.destroy',
        'users.index', 'users.store', 'users.update', 'users.disable', 'users.enable',
    ];

    /** @var array<string, int|string> o que entra no lugar de cada parâmetro de rota */
    private array $parametros = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        // Registros de verdade: com um id que não existe a resposta seria 404 e não provaria nada sobre o papel.
        $this->parametros = [
            'member' => Member::factory()->create()->id,
            'origin' => Origin::factory()->create()->id,
            'category' => Category::factory()->create()->id,
            'movement' => Movement::factory()->create()->id,
            'receipt' => Receipt::factory()->create()->id,
            'user' => User::factory()->viewer()->create()->id,
            'token' => 'token-qualquer',
        ];
    }

    private function rota(string $nome): Rota
    {
        $rota = collect(Route::getRoutes()->getRoutes())->first(fn (Rota $rota) => ($rota->getName() ?? $rota->uri()) === $nome);

        $this->assertNotNull($rota, "A rota «{$nome}» não existe.");

        return $rota;
    }

    /** @return array{0: string, 1: string} o método e o endereço para chamar a rota */
    private function pedido(string $nome): array
    {
        $rota = $this->rota($nome);

        $endereco = preg_replace_callback('/\{(\w+)\??\}/', fn (array $achado): string => (string) $this->parametros[$achado[1]], $rota->uri());

        return [$rota->methods()[0], '/'.ltrim($endereco, '/')];
    }

    public function test_toda_rota_registrada_esta_numa_das_listas(): void
    {
        $registradas = collect(Route::getRoutes()->getRoutes())
            ->map(fn (Rota $rota) => $rota->getName() ?? $rota->uri())
            ->sort()->values()->all();

        $classificadas = collect([...self::PUBLICAS, ...self::DA_SESSAO, ...self::LEITURA, ...self::SO_DO_ADMINISTRADOR])
            ->sort()->values()->all();

        $this->assertSame($classificadas, $registradas, 'Rota nova ou removida: decida quem pode usá-la e atualize as listas.');
    }

    public function test_o_que_os_dois_papeis_usam_no_painel_so_le(): void
    {
        foreach (self::LEITURA as $nome) {
            $this->assertSame(['GET', 'HEAD'], $this->rota($nome)->methods(), "A rota «{$nome}» está como leitura.");
        }
    }

    public function test_o_visualizador_leva_403_em_tudo_o_que_e_so_do_administrador(): void
    {
        $viewer = User::factory()->viewer()->create();

        foreach (self::SO_DO_ADMINISTRADOR as $nome) {
            [$metodo, $endereco] = $this->pedido($nome);

            $this->assertSame(403, $this->actingAs($viewer)->call($metodo, $endereco)->getStatusCode(), "Visualizador em «{$nome}».");
        }

        $this->assertSame(0, AuditLog::query()->count());
    }

    public function test_o_visualizador_abre_tudo_o_que_e_de_leitura(): void
    {
        $viewer = User::factory()->viewer()->create();

        foreach (self::LEITURA as $nome) {
            [$metodo, $endereco] = $this->pedido($nome);
            $consulta = $nome === 'reports.download' ? '?formato=xlsx' : '';

            $this->assertSame(200, $this->actingAs($viewer)->call($metodo, $endereco.$consulta)->getStatusCode(), "Visualizador em «{$nome}».");
        }
    }

    public function test_quem_nao_entrou_so_passa_nas_rotas_publicas(): void
    {
        foreach ([...self::DA_SESSAO, ...self::LEITURA, ...self::SO_DO_ADMINISTRADOR] as $nome) {
            [$metodo, $endereco] = $this->pedido($nome);

            $this->call($metodo, $endereco)->assertRedirect('/login');
        }

        $this->assertSame(0, AuditLog::query()->count());
    }

    /** 🔒 Vale também para as rotas que o Fortify registra sozinho. */
    public function test_conta_desativada_nao_usa_rota_nenhuma_de_dentro(): void
    {
        $desativado = User::factory()->admin()->disabled()->create();

        foreach ([...self::DA_SESSAO, ...self::LEITURA, ...self::SO_DO_ADMINISTRADOR] as $nome) {
            [$metodo, $endereco] = $this->pedido($nome);

            $this->actingAs($desativado)->call($metodo, $endereco)->assertRedirect('/login');
            $this->assertGuest();
        }

        $this->assertSame(0, AuditLog::query()->count());
    }

    public function test_a_confirmacao_de_senha_do_pacote_volta_ao_painel_em_vez_de_dar_erro(): void
    {
        $this->actingAs(User::factory()->viewer()->create())->get('/user/confirm-password')->assertRedirect('/dashboard');
    }

    public function test_o_painel_nao_entrega_arquivo_do_disco(): void
    {
        $this->assertFalse(Route::has('storage.local'));
        $this->assertFalse(Route::has('storage.local.upload'));
        $this->get('/storage/qualquer.txt')->assertNotFound();
    }
}
