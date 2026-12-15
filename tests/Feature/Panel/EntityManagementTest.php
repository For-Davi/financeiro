<?php

namespace Tests\Feature\Panel;

use App\Domain\Enums\EntityKind;
use App\Domain\Enums\OriginKind;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Member;
use App\Models\Origin;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Domain\Actions\Concerns\SnapshotsDomainState;
use Tests\TestCase;

/**
 * F6-06: o administrador cria, edita, arquiva e desarquiva devedores, origens e categorias pelas telas (as rotas, o 403 do
 * visualizador e as listas: `EntityScreensTest`; o histórico: `EntityAuditTest`; as regras de dentro das ações, de perto:
 * `UpdateEntityTest`, `CreateEntityTest` e vizinhos). Nomes fictícios.
 */
class EntityManagementTest extends TestCase
{
    use RefreshDatabase;
    use SnapshotsDomainState;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->admin = User::factory()->admin()->create(['name' => 'Ana']);
    }

    /** @return array<string, array{0: EntityKind, 1: string, 2: string, 3: string, 4: string}> */
    public static function cadastros(): array
    {
        return [
            'devedor' => [EntityKind::Member, '/devedores', 'Devedor cadastrado.', 'Devedor arquivado.', 'Devedor desarquivado.'],
            'origem' => [EntityKind::Origin, '/origens', 'Origem cadastrada.', 'Origem arquivada.', 'Origem desarquivada.'],
            'categoria' => [EntityKind::Category, '/categorias', 'Categoria cadastrada.', 'Categoria arquivada.', 'Categoria desarquivada.'],
        ];
    }

    /** @return array<string, array{0: EntityKind, 1: string}> */
    public static function telas(): array
    {
        return array_map(fn (array $c): array => [$c[0], $c[1]], self::cadastros());
    }

    /** O corpo que o formulário manda: o cadastro inteiro. */
    private function corpo(EntityKind $kind, string $nome = 'Nubank'): array
    {
        return match ($kind) {
            EntityKind::Member => ['name' => $nome, 'aliases' => ''],
            EntityKind::Origin => ['name' => $nome, 'kind' => 'card', 'payday' => 10, 'member_id' => 'none'],
            EntityKind::Category => ['name' => $nome],
        };
    }

    /** Um cadastro já gravado igual ao que {@see self::corpo()} manda (para "salvar sem mudar nada"). */
    private function gravado(EntityKind $kind, string $nome = 'Nubank'): Model
    {
        return $this->criarEntidade($kind, match ($kind) {
            EntityKind::Origin => ['name' => $nome, 'kind' => OriginKind::Card, 'payday' => 10, 'member_id' => null],
            default => ['name' => $nome],
        });
    }

    /** @param  string|null  $voltarPara  de onde o pedido "veio" (o erro de validação volta para lá); padrão: a lista da tela */
    private function gravar(string $metodo, string $uri, array $corpo, ?string $voltarPara = null): TestResponse
    {
        return $this->actingAs($this->admin)
            ->from($voltarPara ?? preg_replace('#/\d+.*$#', '', $uri))
            ->call($metodo, $uri, $corpo);
    }

    private function assertNadaMudou(array $antes): void
    {
        $this->assertSame($antes, $this->estadoDasEntidades());
        $this->assertSame(0, AuditLog::query()->count(), 'nada pode ter ido para o histórico');
    }

    // ------------------------------------------------------------------ criar

    #[DataProvider('cadastros', validateArgumentCount: false)]
    public function test_cria_o_cadastro_e_avisa_na_tela(EntityKind $kind, string $uri, string $criado): void
    {
        $this->gravar('post', $uri, $this->corpo($kind, '  Nubank  '))
            ->assertRedirect($uri)
            ->assertInertiaFlash('toast.type', 'success')
            ->assertInertiaFlash('toast.message', $criado);

        $this->assertSame('Nubank', $kind->modelClass()::query()->sole()->name);
    }

    public function test_cria_o_devedor_com_apelidos_um_por_linha_limpos_e_sem_repetir(): void
    {
        $this->gravar('post', '/devedores', ['name' => ' Beatriz   Souza ', 'aliases' => " Bia \n\n  bibi  \r\n Bia \n   \n"])
            ->assertRedirect('/devedores');

        $devedor = Member::query()->sole();

        $this->assertSame('Beatriz Souza', $devedor->name);
        $this->assertSame(['Bia', 'bibi'], $devedor->aliases);
    }

    public function test_cria_o_devedor_com_apelidos_em_lista_ou_sem_apelidos(): void
    {
        $this->gravar('post', '/devedores', ['name' => 'Beatriz', 'aliases' => ['Bia']])->assertRedirect('/devedores');
        $this->gravar('post', '/devedores', ['name' => 'Fulano', 'aliases' => null])->assertRedirect('/devedores');
        $this->gravar('post', '/devedores', ['name' => 'Ciclano', 'aliases' => ''])->assertRedirect('/devedores');

        $this->assertSame(['Bia'], Member::query()->where('name', 'Beatriz')->sole()->aliases);
        $this->assertNull(Member::query()->where('name', 'Fulano')->sole()->aliases);
        $this->assertNull(Member::query()->where('name', 'Ciclano')->sole()->aliases);
    }

    /** Qualquer quebra de linha separa os apelidos (Windows, Mac antigo, Unicode), e não só o `\n`. */
    public function test_apelidos_podem_ser_separados_por_qualquer_quebra_de_linha(): void
    {
        $this->gravar('post', '/devedores', ['name' => 'Beatriz', 'aliases' => "Bia\rBibi\u{2028}Bea\nBeca\r\nBe"])
            ->assertRedirect('/devedores');

        $this->assertSame(['Bia', 'Bibi', 'Bea', 'Beca', 'Be'], Member::query()->sole()->aliases);
    }

    public function test_cria_a_origem_com_tipo_vencimento_e_titular(): void
    {
        $titular = Member::factory()->create(['name' => 'Fulano']);

        $this->gravar('post', '/origens', ['name' => 'Nubank', 'kind' => 'card', 'payday' => '10', 'member_id' => (string) $titular->id])
            ->assertRedirect('/origens');

        $origem = Origin::query()->sole();

        $this->assertSame(OriginKind::Card, $origem->kind);
        $this->assertSame(10, $origem->payday);
        $this->assertSame($titular->id, $origem->member_id);
    }

    public function test_cria_a_origem_sem_titular_e_sem_vencimento(): void
    {
        $this->gravar('post', '/origens', ['name' => 'Lote 1', 'kind' => 'batch', 'payday' => '', 'member_id' => 'none'])->assertRedirect('/origens');
        $this->gravar('post', '/origens', ['name' => 'Banco Alfa', 'kind' => 'bank', 'payday' => null, 'member_id' => ''])->assertRedirect('/origens');

        foreach (Origin::query()->get() as $origem) {
            $this->assertNull($origem->payday);
            $this->assertNull($origem->member_id);
        }

        $this->assertSame(2, Origin::query()->count());
    }

    public function test_aceita_os_quatro_tipos_de_origem(): void
    {
        foreach (['card', 'bank', 'batch', 'other'] as $tipo) {
            $this->gravar('post', '/origens', ['name' => "Origem {$tipo}", 'kind' => $tipo, 'payday' => null, 'member_id' => 'none'])
                ->assertRedirect('/origens');
        }

        $this->assertEqualsCanonicalizing(['card', 'bank', 'batch', 'other'], Origin::query()->get()->map(fn (Origin $o) => $o->kind->value)->all());
    }

    /** O limite é "no máximo": 120 caracteres no nome e no apelido, 50 apelidos e os dias 1 e 31 passam. */
    public function test_os_limites_exatos_sao_aceitos(): void
    {
        $apelidos = array_map(fn (int $n): string => "Apelido {$n}", range(1, 49));
        $apelidos[] = str_repeat('b', 120);

        $this->gravar('post', '/devedores', ['name' => str_repeat('a', 120), 'aliases' => implode("\n", $apelidos)])
            ->assertRedirect('/devedores')
            ->assertSessionHasNoErrors();

        $devedor = Member::query()->sole();
        $this->assertSame(120, mb_strlen($devedor->name));
        $this->assertCount(50, $devedor->aliases);

        foreach ([1, 31] as $dia) {
            $this->gravar('post', '/origens', ['name' => "Origem {$dia}", 'kind' => 'card', 'payday' => $dia, 'member_id' => 'none'])
                ->assertRedirect('/origens')
                ->assertSessionHasNoErrors();
        }

        $this->assertEqualsCanonicalizing([1, 31], Origin::query()->pluck('payday')->all());
    }

    /** 🔒 Campo a mais no corpo da requisição não vira dado: o cadastro nasce ativo e com id próprio. */
    #[DataProvider('telas')]
    public function test_campos_a_mais_no_corpo_sao_ignorados(EntityKind $kind, string $uri): void
    {
        $extras = ['id' => 999_999, 'archived_at' => now()->toDateTimeString(), 'created_at' => '2000-01-01 00:00:00'];

        $this->gravar('post', $uri, [...$this->corpo($kind), ...$extras])->assertRedirect($uri);

        $criado = $kind->modelClass()::query()->sole();
        $this->assertNotSame(999_999, $criado->getKey());
        $this->assertNull($criado->archived_at);
        $this->assertNotSame(2000, $criado->created_at->year);

        $this->gravar('put', "{$uri}/{$criado->getKey()}", [...$this->corpo($kind, 'Inter'), ...$extras], $uri)->assertRedirect($uri);

        $editado = $kind->modelClass()::query()->sole();
        $this->assertSame('Inter', $editado->name);
        $this->assertNull($editado->archived_at);
        $this->assertNotSame(2000, $editado->created_at->year);
    }

    // ------------------------------------------------------------------ editar

    #[DataProvider('telas')]
    public function test_edita_o_cadastro_e_avisa_na_tela(EntityKind $kind, string $uri): void
    {
        $alvo = $this->gravado($kind, 'Nubank');

        $this->gravar('put', "{$uri}/{$alvo->getKey()}", $this->corpo($kind, 'Inter'), $uri)
            ->assertRedirect($uri)
            ->assertInertiaFlash('toast.type', 'success')
            ->assertInertiaFlash('toast.message', 'Alterações salvas.');

        $this->assertSame('Inter', $alvo->fresh()->name);
    }

    public function test_edita_os_apelidos_do_devedor_e_apagar_todos_deixa_null(): void
    {
        $devedor = Member::factory()->withAliases('Bia')->create(['name' => 'Beatriz']);

        $this->gravar('put', "/devedores/{$devedor->id}", ['name' => 'Beatriz', 'aliases' => "Bibi\nBea"], '/devedores')->assertRedirect('/devedores');
        $this->assertSame(['Bibi', 'Bea'], $devedor->fresh()->aliases);

        $this->gravar('put', "/devedores/{$devedor->id}", ['name' => 'Beatriz', 'aliases' => ''], '/devedores')->assertRedirect('/devedores');
        $this->assertNull($devedor->fresh()->aliases);
    }

    public function test_edita_a_origem_inteira_e_tira_o_titular_com_none(): void
    {
        $antigo = Member::factory()->create(['name' => 'Fulano']);
        $novo = Member::factory()->create(['name' => 'Beatriz']);
        $origem = Origin::factory()->for($antigo)->create(['name' => 'Nubank', 'kind' => OriginKind::Card, 'payday' => 10]);

        $this->gravar('put', "/origens/{$origem->id}", ['name' => 'Nu Pagamentos', 'kind' => 'bank', 'payday' => '25', 'member_id' => (string) $novo->id], '/origens')
            ->assertRedirect('/origens');

        $origem->refresh();
        $this->assertSame(['Nu Pagamentos', OriginKind::Bank, 25, $novo->id], [$origem->name, $origem->kind, $origem->payday, $origem->member_id]);

        $this->gravar('put', "/origens/{$origem->id}", ['name' => 'Nu Pagamentos', 'kind' => 'bank', 'payday' => '', 'member_id' => 'none'], '/origens')
            ->assertRedirect('/origens');

        $origem->refresh();
        $this->assertNull($origem->payday);
        $this->assertNull($origem->member_id);
    }

    #[DataProvider('telas')]
    public function test_salvar_sem_mudar_nada_avisa_mas_nao_grava_nem_registra(EntityKind $kind, string $uri): void
    {
        $alvo = $this->gravado($kind);
        $antes = $this->estadoDasEntidades();

        Log::spy();

        $this->gravar('put', "{$uri}/{$alvo->getKey()}", $this->corpo($kind), $uri)
            ->assertRedirect($uri)
            ->assertInertiaFlash('toast.message', 'Alterações salvas.');

        $this->assertNadaMudou($antes);
        Log::shouldNotHaveReceived('info');
    }

    // --------------------------------------------------- arquivar e desarquivar

    #[DataProvider('cadastros')]
    public function test_arquiva_e_desarquiva_e_avisa_na_tela(EntityKind $kind, string $uri, string $criado, string $arquivado, string $desarquivado): void
    {
        $alvo = $this->criarEntidade($kind, ['name' => 'Nubank']);

        $this->gravar('post', "{$uri}/{$alvo->getKey()}/arquivar", [], $uri)
            ->assertRedirect($uri)
            ->assertInertiaFlash('toast.type', 'success')
            ->assertInertiaFlash('toast.message', $arquivado);

        $this->assertNotNull($alvo->fresh()->archived_at);

        $this->gravar('post', "{$uri}/{$alvo->getKey()}/desarquivar", [], $uri)
            ->assertRedirect($uri)
            ->assertInertiaFlash('toast.type', 'success')
            ->assertInertiaFlash('toast.message', $desarquivado);

        $this->assertNull($alvo->fresh()->archived_at);
    }

    /** Nada é apagado de vez: o cadastro arquivado continua no banco, com os lançamentos apontando para ele. */
    #[DataProvider('telas')]
    public function test_arquivar_nao_apaga_a_linha(EntityKind $kind, string $uri): void
    {
        $alvo = $this->criarEntidade($kind, ['name' => 'Nubank']);

        $this->gravar('post', "{$uri}/{$alvo->getKey()}/arquivar", [], $uri)->assertRedirect($uri);

        $this->assertSame(1, $kind->modelClass()::query()->count());
    }

    public function test_nao_existe_rota_de_excluir(): void
    {
        foreach (['/devedores', '/origens', '/categorias'] as $uri) {
            $this->actingAs($this->admin)->delete("{$uri}/1")->assertMethodNotAllowed();
        }
    }

    // ------------------------------------------------------------- 404

    #[DataProvider('telas')]
    public function test_cadastro_que_nao_existe_da_404(EntityKind $kind, string $uri): void
    {
        $this->actingAs($this->admin)->put("{$uri}/999999", $this->corpo($kind))->assertNotFound();
        $this->actingAs($this->admin)->post("{$uri}/999999/arquivar")->assertNotFound();
        $this->actingAs($this->admin)->post("{$uri}/999999/desarquivar")->assertNotFound();
    }

    // ------------------------------------------- recusas das regras de domínio

    #[DataProvider('telas')]
    public function test_nome_ja_usado_por_outro_cadastro_ativo_e_recusado_ao_criar(EntityKind $kind, string $uri): void
    {
        $this->criarEntidade($kind, ['name' => 'Itaú']);
        $antes = $this->estadoDasEntidades();

        $this->gravar('post', $uri, $this->corpo($kind, 'ITAU'))
            ->assertRedirect($uri)
            ->assertSessionHasErrors(['form' => "«ITAU» não pode ser usado: já existe {$kind->label()} «Itaú» com esse nome."]);

        $this->assertNadaMudou($antes);
    }

    #[DataProvider('telas')]
    public function test_nome_ja_usado_por_outro_cadastro_ativo_e_recusado_ao_editar(EntityKind $kind, string $uri): void
    {
        $this->criarEntidade($kind, ['name' => 'Itaú']);
        $alvo = $this->gravado($kind, 'Nubank');
        $antes = $this->estadoDasEntidades();

        $this->gravar('put', "{$uri}/{$alvo->getKey()}", $this->corpo($kind, 'itau'), $uri)
            ->assertRedirect($uri)
            ->assertSessionHasErrors(['form' => "«itau» não pode ser usado: já existe {$kind->label()} «Itaú» com esse nome."]);

        $this->assertNadaMudou($antes);
    }

    public function test_apelido_de_outro_devedor_e_recusado(): void
    {
        Member::factory()->withAliases('Bia')->create(['name' => 'Beatriz Souza']);
        $antes = $this->estadoDasEntidades();

        $this->gravar('post', '/devedores', ['name' => 'Fulano', 'aliases' => "Fu\nbia"])
            ->assertRedirect('/devedores')
            ->assertSessionHasErrors(['form' => '«bia» não pode ser usado: já existe devedor «Beatriz Souza» com esse apelido.']);

        $this->assertNadaMudou($antes);
    }

    #[DataProvider('telas')]
    public function test_cadastro_arquivado_nao_pode_ser_editado(EntityKind $kind, string $uri): void
    {
        $alvo = $this->criarEntidade($kind, ['name' => 'Nubank', 'archived_at' => now()]);
        $antes = $this->estadoDasEntidades();
        $final = $kind->isFeminine() ? 'arquivada' : 'arquivado';

        $this->gravar('put', "{$uri}/{$alvo->getKey()}", $this->corpo($kind, 'Inter'), $uri)
            ->assertRedirect($uri)
            ->assertSessionHasErrors(['form' => ucfirst($kind->label())." «Nubank» está {$final}: desarquive antes de editar."]);

        $this->assertNadaMudou($antes);
    }

    #[DataProvider('telas')]
    public function test_arquivar_quem_ja_esta_arquivado_e_recusado_na_pagina(EntityKind $kind, string $uri): void
    {
        $alvo = $this->criarEntidade($kind, ['name' => 'Nubank', 'archived_at' => now()]);
        $antes = $this->estadoDasEntidades();
        $final = $kind->isFeminine() ? 'arquivada' : 'arquivado';

        $this->gravar('post', "{$uri}/{$alvo->getKey()}/arquivar", [], $uri)
            ->assertRedirect($uri)
            ->assertSessionHasErrors(['entity' => ucfirst($kind->label())." «Nubank» já está {$final}."]);

        $this->assertNadaMudou($antes);
    }

    #[DataProvider('telas')]
    public function test_desarquivar_quem_nao_esta_arquivado_e_recusado_na_pagina(EntityKind $kind, string $uri): void
    {
        $alvo = $this->criarEntidade($kind, ['name' => 'Nubank']);
        $antes = $this->estadoDasEntidades();
        $final = $kind->isFeminine() ? 'arquivada' : 'arquivado';

        $this->gravar('post', "{$uri}/{$alvo->getKey()}/desarquivar", [], $uri)
            ->assertRedirect($uri)
            ->assertSessionHasErrors(['entity' => ucfirst($kind->label())." «Nubank» não está {$final}."]);

        $this->assertNadaMudou($antes);
    }

    /** O nome foi tomado por outro cadastro ativo enquanto este estava arquivado. */
    #[DataProvider('telas')]
    public function test_desarquivar_com_o_nome_tomado_por_outro_e_recusado_na_pagina(EntityKind $kind, string $uri): void
    {
        $alvo = $this->criarEntidade($kind, ['name' => 'Nubank', 'archived_at' => now()]);
        $this->criarEntidade($kind, ['name' => 'Nubank']);
        $antes = $this->estadoDasEntidades();

        $this->gravar('post', "{$uri}/{$alvo->getKey()}/desarquivar", [], $uri)
            ->assertRedirect($uri)
            ->assertSessionHasErrors('entity');

        $this->assertNotNull($alvo->fresh()->archived_at);
        $this->assertNadaMudou($antes);
    }

    public function test_origem_com_titular_arquivado_e_recusada(): void
    {
        $titular = Member::factory()->archived()->create(['name' => 'Fulano']);
        $antes = $this->estadoDasEntidades();

        $this->gravar('post', '/origens', ['name' => 'Nubank', 'kind' => 'card', 'payday' => 10, 'member_id' => (string) $titular->id])
            ->assertRedirect('/origens')
            ->assertSessionHasErrors(['form' => 'Devedor «Fulano» está arquivado.']);

        $this->assertNadaMudou($antes);
    }

    // -------------------------------------------------- validação do pedido

    /**
     * @return array<string, array{0: EntityKind, 1: array<string, mixed>, 2: list<string>, 3: string}> o tipo, o que trocar
     *                                                                                                  no corpo válido, o que tirar dele e o campo que tem de acusar erro
     */
    public static function pedidosInvalidos(): array
    {
        return [
            'devedor sem nome' => [EntityKind::Member, [], ['name'], 'name'],
            'devedor com nome em branco' => [EntityKind::Member, ['name' => '   '], [], 'name'],
            'devedor com nome comprido demais' => [EntityKind::Member, ['name' => str_repeat('a', 121)], [], 'name'],
            'devedor com nome que não é texto' => [EntityKind::Member, ['name' => ['a']], [], 'name'],
            'devedor sem o campo apelidos' => [EntityKind::Member, [], ['aliases'], 'aliases'],
            'devedor com apelidos que não são texto nem lista' => [EntityKind::Member, ['aliases' => 5], [], 'aliases'],
            'devedor com 51 apelidos' => [EntityKind::Member, ['aliases' => implode("\n", array_map(fn (int $n): string => "Apelido {$n}", range(1, 51)))], [], 'aliases'],
            'devedor com apelido comprido demais' => [EntityKind::Member, ['aliases' => str_repeat('a', 121)], [], 'aliases.0'],
            'origem sem nome' => [EntityKind::Origin, [], ['name'], 'name'],
            'origem sem tipo' => [EntityKind::Origin, [], ['kind'], 'kind'],
            'origem com tipo que não existe' => [EntityKind::Origin, ['kind' => 'xyz'], [], 'kind'],
            'origem com vencimento 0' => [EntityKind::Origin, ['payday' => 0], [], 'payday'],
            'origem com vencimento 32' => [EntityKind::Origin, ['payday' => 32], [], 'payday'],
            'origem com vencimento em texto' => [EntityKind::Origin, ['payday' => 'abc'], [], 'payday'],
            'origem com vencimento quebrado' => [EntityKind::Origin, ['payday' => '1.5'], [], 'payday'],
            'origem sem o campo vencimento' => [EntityKind::Origin, [], ['payday'], 'payday'],
            'origem sem o campo titular' => [EntityKind::Origin, [], ['member_id'], 'member_id'],
            'origem com titular que não existe' => [EntityKind::Origin, ['member_id' => '999999'], [], 'member_id'],
            'origem com titular em texto' => [EntityKind::Origin, ['member_id' => 'abc'], [], 'member_id'],
            'categoria sem nome' => [EntityKind::Category, [], ['name'], 'name'],
            'categoria com nome comprido demais' => [EntityKind::Category, ['name' => str_repeat('a', 121)], [], 'name'],
        ];
    }

    private function corpoInvalido(EntityKind $kind, array $troca, array $tirar): array
    {
        return array_diff_key([...$this->corpo($kind, 'Inter'), ...$troca], array_flip($tirar));
    }

    #[DataProvider('pedidosInvalidos')]
    public function test_pedido_invalido_ao_criar_e_recusado_sem_gravar(EntityKind $kind, array $troca, array $tirar, string $campo): void
    {
        $uri = $this->uriDe($kind);
        $antes = $this->estadoDasEntidades();

        $this->gravar('post', $uri, $this->corpoInvalido($kind, $troca, $tirar))
            ->assertRedirect($uri)
            ->assertSessionHasErrors($campo);

        $this->assertNadaMudou($antes);
    }

    #[DataProvider('pedidosInvalidos')]
    public function test_pedido_invalido_ao_editar_e_recusado_sem_gravar(EntityKind $kind, array $troca, array $tirar, string $campo): void
    {
        $uri = $this->uriDe($kind);
        $alvo = $this->gravado($kind, 'Nubank');
        $antes = $this->estadoDasEntidades();

        $this->gravar('put', "{$uri}/{$alvo->getKey()}", $this->corpoInvalido($kind, $troca, $tirar), $uri)
            ->assertRedirect($uri)
            ->assertSessionHasErrors($campo);

        $this->assertNadaMudou($antes);
    }

    /** Um pedido sem o campo não pode apagar o que estava gravado (por isso os opcionais são obrigatórios no corpo). */
    public function test_pedido_sem_apelidos_nao_apaga_os_apelidos_gravados(): void
    {
        $devedor = Member::factory()->withAliases('Bia')->create(['name' => 'Beatriz']);

        $this->gravar('put', "/devedores/{$devedor->id}", ['name' => 'Beatriz Souza'], '/devedores')->assertSessionHasErrors('aliases');

        $this->assertSame(['Bia'], $devedor->fresh()->aliases);
        $this->assertSame('Beatriz', $devedor->fresh()->name);
    }

    public function test_pedido_sem_vencimento_nem_titular_nao_apaga_o_que_estava_gravado(): void
    {
        $titular = Member::factory()->create();
        $origem = Origin::factory()->for($titular)->create(['name' => 'Nubank', 'kind' => OriginKind::Card, 'payday' => 10]);

        $this->gravar('put', "/origens/{$origem->id}", ['name' => 'Nubank', 'kind' => 'card'], '/origens')
            ->assertSessionHasErrors(['payday', 'member_id']);

        $this->assertSame([10, $titular->id], [$origem->fresh()->payday, $origem->fresh()->member_id]);
    }

    /** As mensagens chamam cada campo pelo nome da tela, em português (e não por `payday` ou `member_id`). */
    public function test_as_mensagens_chamam_os_campos_pelo_nome_em_portugues(): void
    {
        $this->gravar('post', '/origens', ['name' => '', 'kind' => 'xyz', 'payday' => 40, 'member_id' => '999999'])
            ->assertSessionHasErrors([
                'name' => 'O campo nome é obrigatório.',
                'kind' => 'O valor escolhido para tipo é inválido.',
                'payday' => 'O campo dia de vencimento deve estar entre 1 e 31.',
                'member_id' => 'O valor escolhido para titular é inválido.',
            ]);

        $this->gravar('post', '/devedores', ['name' => 'Beatriz'])
            ->assertSessionHasErrors(['aliases' => 'O campo apelidos deve estar presente.']);
    }

    private function uriDe(EntityKind $kind): string
    {
        return match ($kind) {
            EntityKind::Member => '/devedores',
            EntityKind::Origin => '/origens',
            EntityKind::Category => '/categorias',
        };
    }

    // ---------------------------------------------------------------- log

    /** 🔒 O log registra só ação, tipo e ids: nunca o nome de um devedor. */
    public function test_o_log_traz_so_acao_tipo_e_ids_e_nunca_o_nome(): void
    {
        Log::spy();

        $this->gravar('post', '/categorias', ['name' => 'Nome Secreto'])->assertRedirect('/categorias');

        $id = Category::query()->sole()->id;

        Log::shouldHaveReceived('info')
            ->withArgs(fn (string $mensagem, array $contexto = []): bool => $mensagem === 'painel.cadastro_gravado'
                && $contexto === ['acao' => 'create', 'tipo' => 'category', 'id' => $id, 'por' => $this->admin->id]
                && ! str_contains((string) json_encode($contexto), 'Secreto'))
            ->once();
    }

    #[DataProvider('telas')]
    public function test_cada_acao_deixa_uma_linha_de_log(EntityKind $kind, string $uri): void
    {
        $alvo = $this->gravado($kind, 'Nubank');

        Log::spy();

        $this->gravar('put', "{$uri}/{$alvo->getKey()}", $this->corpo($kind, 'Inter'), $uri);
        $this->gravar('post', "{$uri}/{$alvo->getKey()}/arquivar", [], $uri);
        $this->gravar('post', "{$uri}/{$alvo->getKey()}/desarquivar", [], $uri);

        foreach (['update', 'archive', 'unarchive'] as $acao) {
            Log::shouldHaveReceived('info')
                ->withArgs(fn (string $mensagem, array $contexto = []): bool => $mensagem === 'painel.cadastro_gravado'
                    && $contexto === ['acao' => $acao, 'tipo' => $kind->value, 'id' => $alvo->getKey(), 'por' => $this->admin->id])
                ->once();
        }
    }

    public function test_recusa_nao_deixa_log_de_gravacao(): void
    {
        $this->criarEntidade(EntityKind::Category, ['name' => 'Itaú']);

        Log::spy();

        $this->gravar('post', '/categorias', ['name' => 'Itaú'])->assertSessionHasErrors('form');

        Log::shouldNotHaveReceived('info');
    }
}
