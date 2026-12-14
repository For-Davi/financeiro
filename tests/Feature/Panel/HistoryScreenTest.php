<?php

namespace Tests\Feature\Panel;

use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Member;
use App\Models\Origin;
use App\Models\TelegramUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * F6-05: a tela de histórico, só leitura. Todos os logados veem o que foi gravado nos dados; o que aconteceu com as
 * contas do painel, só o administrador. Nomes fictícios.
 */
class HistoryScreenTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->admin = User::factory()->admin()->create(['name' => 'Ana']);
    }

    /** @return list<array<string, mixed>> */
    private function linhas(TestResponse $resposta): array
    {
        return $resposta->viewData('page')['props']['entries']['data'];
    }

    private function abrir(?User $quem = null, string $url = '/historico'): TestResponse
    {
        return $this->actingAs($quem ?? $this->admin)->get($url)->assertOk();
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     * @return array<string, mixed> a linha como a tela a recebe
     */
    private function mostrar(string $tipo, string $acao, ?array $before, ?array $after): array
    {
        AuditLog::factory()->create([
            'subject_type' => $tipo, 'subject_id' => 7, 'action' => $acao, 'before' => $before, 'after' => $after,
        ]);

        return $this->linhas($this->abrir())[0];
    }

    public function test_visitante_vai_para_o_login(): void
    {
        $this->get('/historico')->assertRedirect('/login');
    }

    public function test_conta_desativada_nao_abre(): void
    {
        $this->actingAs(User::factory()->viewer()->disabled()->create())->get('/historico')->assertRedirect('/login');
    }

    public function test_administrador_e_visualizador_abrem_a_tela(): void
    {
        foreach ([$this->admin, User::factory()->viewer()->create()] as $quem) {
            $this->abrir($quem)->assertInertia(fn (Assert $page) => $page->component('history/index')->has('entries.data', 0));
        }
    }

    public function test_a_tela_nao_aceita_gravacao(): void
    {
        $this->actingAs($this->admin)->post('/historico')->assertMethodNotAllowed();
        $this->actingAs($this->admin)->delete('/historico')->assertMethodNotAllowed();
    }

    public function test_o_visualizador_nao_ve_o_que_aconteceu_com_as_contas(): void
    {
        AuditLog::factory()->panel($this->admin)->create([
            'subject_type' => 'user', 'after' => ['name' => 'Beto', 'email' => 'beto@example.com', 'role' => 'viewer'],
        ]);
        AuditLog::factory()->create(['subject_type' => 'category', 'after' => ['name' => 'Mercado']]);

        $doAdmin = $this->linhas($this->abrir());
        $this->assertSame(['Categoria', 'Conta'], array_map(fn (array $l): string => explode(' #', $l['subject'])[0], $doAdmin));

        $resposta = $this->abrir(User::factory()->viewer()->create());
        $this->assertSame(['Mercado'], array_column($this->linhas($resposta), 'summary'));
        $this->assertSame(1, $resposta->viewData('page')['props']['entries']['total']);
        $this->assertStringNotContainsString('beto@example.com', (string) json_encode($resposta->viewData('page')));
    }

    public function test_mais_novos_primeiro_e_em_paginas_de_50(): void
    {
        $ids = AuditLog::factory()->count(51)->create()->pluck('id')->all();

        $primeira = $this->abrir();
        $this->assertSame(array_slice(array_reverse($ids), 0, 50), array_column($this->linhas($primeira), 'id'));
        $primeira->assertInertia(fn (Assert $page) => $page
            ->where('entries.current_page', 1)
            ->where('entries.last_page', 2)
            ->where('entries.total', 51)
            ->where('entries.prev_page_url', null)
            ->whereNot('entries.next_page_url', null));

        $this->assertSame([$ids[0]], array_column($this->linhas($this->abrir(url: '/historico?page=2')), 'id'));
    }

    public function test_o_navegador_recebe_so_o_texto_pronto(): void
    {
        $linha = $this->mostrar('movement', 'create', null, ['value' => '10.00', 'group_id' => 'um-grupo-interno']);

        $this->assertSame(['id', 'at', 'author', 'source', 'action', 'subject', 'summary', 'is_new', 'changes'], array_keys($linha));
        $this->assertStringNotContainsString('um-grupo-interno', (string) json_encode($linha));
    }

    public function test_autor_e_origem(): void
    {
        $this->travelTo('2026-12-14 09:05:00');

        AuditLog::factory()->create(['telegram_user_id' => TelegramUser::factory()->create(['name' => 'Carla', 'username' => 'carla_x'])]);
        AuditLog::factory()->create(['telegram_user_id' => TelegramUser::factory()->create(['name' => null, 'username' => 'davi_x'])]);
        $semNome = TelegramUser::factory()->create(['name' => null, 'username' => null]);
        AuditLog::factory()->create(['telegram_user_id' => $semNome]);
        AuditLog::factory()->panel($this->admin)->create();

        $linhas = $this->linhas($this->abrir());

        $this->assertSame(['Ana', "Pessoa do Telegram #{$semNome->id}", '@davi_x', 'Carla'], array_column($linhas, 'author'));
        $this->assertSame(['panel', 'telegram', 'telegram', 'telegram'], array_column($linhas, 'source'));
        $this->assertSame('14/12/2026 09:05', $linhas[0]['at']);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function acoes(): array
    {
        return [
            'criar' => ['create', 'Criou'], 'alterar' => ['update', 'Alterou'], 'apagar' => ['delete', 'Apagou'],
            'arquivar' => ['archive', 'Arquivou'], 'desarquivar' => ['unarchive', 'Desarquivou'],
            'desfazer' => ['undo', 'Desfez'], 'desativar' => ['disable', 'Desativou'], 'reativar' => ['enable', 'Reativou'],
        ];
    }

    #[DataProvider('acoes')]
    public function test_cada_acao_tem_o_seu_verbo(string $acao, string $verbo): void
    {
        $this->assertSame($verbo, $this->mostrar('category', $acao, null, ['name' => 'Mercado'])['action']);
    }

    public function test_lancamento_criado_mostra_o_que_veio_preenchido_com_nomes_e_formatos(): void
    {
        $devedor = Member::factory()->create(['name' => 'Fulano']);
        $origem = Origin::factory()->create(['name' => 'Cartão Azul']);
        // Arquivada continua aparecendo pelo nome: o histórico é do passado.
        $categoria = Category::factory()->create(['name' => 'Mercado']);
        $categoria->forceFill(['archived_at' => now()])->save();

        $linha = $this->mostrar('movement', 'create', null, [
            'value' => '1234.50', 'installment' => '2/3', 'period' => '2027-01', 'date_buy' => '2026-12-10',
            'member_id' => $devedor->id, 'origin_id' => $origem->id, 'category_id' => $categoria->id,
            'description' => null, 'deleted_at' => null,
        ]);

        $this->assertSame('Lançamento #7', $linha['subject']);
        $this->assertSame('2/3 · 01/2027 · R$ 1.234,50 · Fulano', $linha['summary']);
        $this->assertTrue($linha['is_new']);
        $this->assertSame([
            ['field' => 'Valor', 'from' => null, 'to' => 'R$ 1.234,50'],
            ['field' => 'Parcela', 'from' => null, 'to' => '2/3'],
            ['field' => 'Competência', 'from' => null, 'to' => '01/2027'],
            ['field' => 'Data da compra', 'from' => null, 'to' => '10/12/2026'],
            ['field' => 'Devedor', 'from' => null, 'to' => 'Fulano'],
            ['field' => 'Origem', 'from' => null, 'to' => 'Cartão Azul'],
            ['field' => 'Categoria', 'from' => null, 'to' => 'Mercado'],
        ], $linha['changes']);
    }

    public function test_alteracao_mostra_so_o_que_mudou(): void
    {
        $linha = $this->mostrar('movement', 'update',
            ['value' => '80.00', 'period' => '2027-01', 'description' => 'feira', 'category_id' => 99999, 'deleted_at' => null],
            ['value' => '100.00', 'period' => '2027-01', 'description' => null, 'category_id' => null, 'deleted_at' => null],
        );

        $this->assertFalse($linha['is_new']);
        $this->assertSame([
            ['field' => 'Valor', 'from' => 'R$ 80,00', 'to' => 'R$ 100,00'],
            ['field' => 'Categoria', 'from' => '#99999', 'to' => null],
            ['field' => 'Descrição', 'from' => 'feira', 'to' => null],
        ], $linha['changes']);
    }

    public function test_recebimento(): void
    {
        $devedor = Member::factory()->create(['name' => 'Fulano']);

        $linha = $this->mostrar('receipt', 'create', null, [
            'value' => '300.00', 'period' => '2026-12', 'date_receipt' => '2026-12-05', 'member_id' => $devedor->id,
            'description' => '', 'deleted_at' => null,
        ]);

        $this->assertSame('Recebimento #7', $linha['subject']);
        $this->assertSame('12/2026 · R$ 300,00 · Fulano', $linha['summary']);
        $this->assertSame(['Valor', 'Competência', 'Recebido em', 'Devedor'], array_column($linha['changes'], 'field'));
        $this->assertSame('05/12/2026', $linha['changes'][2]['to']);
    }

    public function test_cadastros_mostram_nome_apelidos_tipo_vencimento_e_titular(): void
    {
        $titular = Member::factory()->create(['name' => 'Fulano']);

        $devedor = $this->mostrar('member', 'create', null, ['name' => 'Beto', 'aliases' => ['Betinho', 'Bê'], 'archived_at' => null]);
        $this->assertSame(['Devedor #7', 'Beto'], [$devedor['subject'], $devedor['summary']]);
        $this->assertSame(['Betinho, Bê'], array_column(array_slice($devedor['changes'], 1), 'to'));

        $origem = $this->mostrar('origin', 'create', null, [
            'name' => 'Cartão Azul', 'kind' => 'card', 'payday' => 10, 'member_id' => $titular->id, 'archived_at' => null,
        ]);
        $this->assertSame('Origem #7', $origem['subject']);
        $this->assertSame([
            ['field' => 'Nome', 'from' => null, 'to' => 'Cartão Azul'],
            ['field' => 'Tipo', 'from' => null, 'to' => 'cartão'],
            ['field' => 'Dia de vencimento', 'from' => null, 'to' => '10'],
            ['field' => 'Titular', 'from' => null, 'to' => 'Fulano'],
        ], $origem['changes']);
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3: string}> */
    public static function situacoes(): array
    {
        return [
            'lançamento' => ['movement', 'deleted_at', 'Ativo', 'Apagado'],
            'recebimento' => ['receipt', 'deleted_at', 'Ativo', 'Apagado'],
            'devedor' => ['member', 'archived_at', 'Ativo', 'Arquivado'],
            'origem' => ['origin', 'archived_at', 'Ativa', 'Arquivada'],
            'categoria' => ['category', 'archived_at', 'Ativa', 'Arquivada'],
            'conta' => ['user', 'disabled_at', 'Ativa', 'Desativada'],
        ];
    }

    #[DataProvider('situacoes')]
    public function test_a_situacao_aparece_na_ida_e_na_volta(string $tipo, string $campo, string $sem, string $com): void
    {
        $ida = $this->mostrar($tipo, 'update', [$campo => null], [$campo => '2026-12-14 10:00:00']);
        $this->assertSame([['field' => 'Situação', 'from' => $sem, 'to' => $com]], $ida['changes']);

        $volta = $this->mostrar($tipo, 'update', [$campo => '2026-12-14 10:00:00'], [$campo => null]);
        $this->assertSame([['field' => 'Situação', 'from' => $com, 'to' => $sem]], $volta['changes']);

        // Continuar apagado (ou arquivado) com outra hora não é mudança de situação.
        $igual = $this->mostrar($tipo, 'update', [$campo => '2026-12-14 10:00:00'], [$campo => '2026-12-14 11:00:00']);
        $this->assertSame([], $igual['changes']);
    }

    public function test_conta_mostra_papel_em_portugues_e_que_a_senha_foi_trocada(): void
    {
        $linha = $this->mostrar('user', 'update',
            ['name' => 'Beto', 'email' => 'beto@example.com', 'role' => 'viewer', 'disabled_at' => null],
            ['name' => 'Beto', 'email' => 'beto@example.com', 'role' => 'admin', 'disabled_at' => null, 'password_changed' => true],
        );

        $this->assertSame('Conta #7', $linha['subject']);
        $this->assertSame('Beto', $linha['summary']);
        $this->assertSame([
            ['field' => 'Papel', 'from' => 'Visualizador', 'to' => 'Administrador'],
            ['field' => 'Senha', 'from' => null, 'to' => 'trocada'],
        ], $linha['changes']);
    }

    public function test_os_nomes_sao_buscados_uma_vez_por_pagina(): void
    {
        $devedores = Member::factory()->count(3)->create();

        foreach ($devedores as $devedor) {
            AuditLog::factory()->create(['after' => ['member_id' => $devedor->id]]);
        }

        $buscas = 0;
        DB::listen(function ($consulta) use (&$buscas): void {
            $buscas += str_contains($consulta->sql, 'from `members`') ? 1 : 0;
        });

        $this->assertSame(
            $devedores->pluck('name')->reverse()->values()->all(),
            array_column($this->linhas($this->abrir()), 'summary'),
        );
        $this->assertSame(1, $buscas);
    }

    public function test_os_autores_sao_buscados_uma_vez_por_pagina(): void
    {
        AuditLog::factory()->count(3)->create();
        AuditLog::factory()->panel(User::factory()->admin()->create())->create();
        AuditLog::factory()->panel(User::factory()->admin()->create())->create();

        $consultas = [];
        DB::listen(function ($consulta) use (&$consultas): void {
            $consultas[] = $consulta->sql;
        });

        $this->abrir();

        $de = fn (string $trecho): int => count(array_filter($consultas, fn (string $sql): bool => str_contains($sql, $trecho)));
        $this->assertSame(1, $de('from `telegram_users`'));
        $this->assertSame(1, $de('from `users` where `users`.`id` in'));
    }
}
