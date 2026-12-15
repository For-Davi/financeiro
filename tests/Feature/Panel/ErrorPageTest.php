<?php

namespace Tests\Feature\Panel;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\TestCase;

/**
 * F6-10: páginas de erro do painel em português (403, 404, 500, 503) e o aviso de sessão vencida (419).
 */
class ErrorPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        // Rotas só de teste, para provocar o que no uso normal é difícil de provocar.
        Route::middleware('web')->get('/_teste/quebra', fn () => throw new RuntimeException('segredo-do-servidor'));
        Route::middleware('web')->get('/_teste/manutencao', fn () => abort(503));
        Route::middleware('web')->get('/_teste/limite', fn () => abort(429));
        Route::middleware('web')->match(['post', 'put', 'delete'], '/_teste/expirou', fn () => abort(419));
    }

    private function paginaDeErro(int $status): \Closure
    {
        return fn (Assert $page) => $page->component('error')->where('status', $status);
    }

    public function test_quem_nao_tem_permissao_ve_a_pagina_de_acesso_negado(): void
    {
        $this->actingAs(User::factory()->viewer()->create())
            ->get('/usuarios')
            ->assertForbidden()
            ->assertInertia($this->paginaDeErro(403));
    }

    public function test_endereco_que_nao_existe_para_quem_entrou_e_para_quem_nao_entrou(): void
    {
        $this->get('/nao-existe')->assertNotFound()->assertInertia($this->paginaDeErro(404));

        $this->actingAs(User::factory()->viewer()->create())
            ->get('/nao-existe')
            ->assertNotFound()
            ->assertInertia($this->paginaDeErro(404));
    }

    public function test_registro_que_nao_existe_da_a_mesma_pagina(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->delete('/lancamentos/999999', ['scope' => 'so_esta'])
            ->assertNotFound()
            ->assertInertia($this->paginaDeErro(404));
    }

    public function test_a_navegacao_do_painel_recebe_a_pagina_de_erro_e_nao_html_solto(): void
    {
        $this->get('/nao-existe', [
            'X-Inertia' => 'true',
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'text/html, application/xhtml+xml',
        ])
            ->assertNotFound()
            ->assertHeader('X-Inertia', 'true')
            ->assertJsonPath('component', 'error')
            ->assertJsonPath('props.status', 404);
    }

    /** 🔒 Só o número vai para a tela: nada da exceção. */
    public function test_erro_do_servidor_sem_debug_mostra_a_pagina_sem_a_mensagem(): void
    {
        config(['app.debug' => false]);

        $this->get('/_teste/quebra')
            ->assertStatus(500)
            ->assertInertia($this->paginaDeErro(500))
            ->assertDontSee('segredo-do-servidor');

        $this->get('/_teste/manutencao')->assertStatus(503)->assertInertia($this->paginaDeErro(503));
    }

    public function test_com_debug_ligado_o_erro_do_servidor_continua_mostrando_o_que_aconteceu(): void
    {
        config(['app.debug' => true]);

        $this->get('/_teste/quebra')->assertStatus(500)->assertSee('segredo-do-servidor');
    }

    public function test_pedido_de_json_continua_recebendo_json(): void
    {
        $this->getJson('/nao-existe')->assertNotFound()->assertJsonStructure(['message']);
    }

    public function test_sessao_vencida_volta_para_a_tela_com_um_aviso(): void
    {
        // 303 em todos: depois de um PUT ou DELETE o navegador tem de voltar com GET.
        foreach (['POST', 'PUT', 'DELETE'] as $metodo) {
            $this->from('/lancamentos')
                ->call($metodo, '/_teste/expirou')
                ->assertStatus(303)
                ->assertRedirect('/lancamentos')
                ->assertInertiaFlash('toast.type', 'warning')
                ->assertInertiaFlash('toast.message', 'A página expirou. Tente de novo.');
        }
    }

    public function test_os_outros_erros_ficam_como_estavam(): void
    {
        $this->get('/_teste/limite')->assertStatus(429)->assertDontSee('data-page', false);
    }

    public function test_se_a_pagina_de_erro_falhar_fica_a_padrao_do_laravel(): void
    {
        $this->app->bind(HandleInertiaRequests::class, fn () => new class extends HandleInertiaRequests
        {
            public function rootView(Request $request): string
            {
                throw new RuntimeException('sem a tela');
            }
        });

        $this->get('/nao-existe')->assertNotFound()->assertDontSee('data-page', false);
    }
}
