<?php

namespace Tests\Feature\Telegram;

use App\Ai\FinanceAgent;
use App\Domain\Enums\Role;
use App\Models\TelegramUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\User\User;
use SergiX44\Nutgram\Testing\FakeNutgram;
use Tests\TestCase;

/**
 * Porteiro do bot (F0-09): quem pode falar, em que tipo de chat e o que acontece
 * com quem não pode. Usa o bot falso do Nutgram: nada sai para o Telegram de verdade.
 * Desde a F1-02 quem é autorizado também é registrado em telegram_users, por isso o
 * banco (financeiro_test, ver a trava em Tests\TestCase) entra nestes testes.
 */
class AllowedUsersTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 111;

    private const VIEWER = 222;

    private const ESTRANHO = 333;

    private const GRUPO = -1001234567890;

    private const TEXTO_FALLBACK = 'Não conheço esse comando. Use /ajuda para ver os comandos.';

    protected function setUp(): void
    {
        parent::setUp();

        // IDs fictícios: os testes nunca dependem dos IDs reais do .env.
        config([
            'financeiro.telegram.admin_ids' => [self::ADMIN],
            'financeiro.telegram.allowed_ids' => [self::VIEWER],
            'financeiro.telegram.enable_meuid' => true,
        ]);
    }

    /**
     * Resolve o bot DEPOIS de ajustar a config (o routes/telegram.php é carregado
     * aqui) e só então espiona o Log: o provider do Nutgram precisa do logger real.
     */
    private function bot(): FakeNutgram
    {
        $bot = app(Nutgram::class);
        Log::spy();

        return $bot;
    }

    private function ouvir(
        FakeNutgram $bot,
        int $usuario,
        string $texto,
        ChatType|string $chat = ChatType::PRIVATE,
        ?string $sobrenome = null,
        ?string $username = null,
    ): FakeNutgram {
        return $this->conversarEm($bot, $usuario, $chat, $sobrenome, $username)->hearText($texto)->reply();
    }

    private function conversarEm(
        FakeNutgram $bot,
        int $usuario,
        ChatType|string $tipoChat,
        ?string $sobrenome = null,
        ?string $username = null,
    ): FakeNutgram {
        $user = new User;
        $user->id = $usuario;
        $user->is_bot = false;
        $user->first_name = 'Teste';
        $user->last_name = $sobrenome;
        $user->username = $username;

        $chat = new Chat;
        $chat->id = $tipoChat === ChatType::PRIVATE ? $usuario : self::GRUPO;
        $chat->type = $tipoChat;

        return $bot->setCommonUser($user)->setCommonChat($chat);
    }

    private function assertAcessoNegado(string $motivo, int $usuario, ?string $tipoChat = 'private'): void
    {
        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn (string $mensagem, array $contexto): bool => $mensagem === 'telegram.acesso_negado'
                && $contexto['motivo'] === $motivo
                && $contexto['from_id'] === $usuario
                && $contexto['chat_type'] === $tipoChat);
    }

    private function assertSemLog(): void
    {
        Log::shouldNotHaveReceived('warning');
    }

    // ---------------------------------------------------------------------
    // Quem está autorizado
    // ---------------------------------------------------------------------

    public function test_admin_recebe_resposta_ao_start(): void
    {
        $bot = $this->bot();

        $this->ouvir($bot, self::ADMIN, '/start')
            ->assertReplyText('Financeiro no ar. Use /ajuda para ver o que eu faço.')
            ->assertCalled('sendMessage', 1);

        $this->assertSemLog();
    }

    public function test_viewer_da_allowlist_recebe_resposta_a_ajuda(): void
    {
        $bot = $this->bot();

        $this->ouvir($bot, self::VIEWER, '/ajuda')->assertCalled('sendMessage', 1);

        $this->assertSemLog();
    }

    public function test_admin_fora_da_allowlist_tambem_e_permitido(): void
    {
        config(['financeiro.telegram.allowed_ids' => []]);
        $bot = $this->bot();

        $this->ouvir($bot, self::ADMIN, '/start')->assertCalled('sendMessage', 1);

        $this->assertSemLog();
    }

    public function test_texto_livre_de_autorizado_vai_para_o_agente(): void
    {
        // O agente falso responde sem chamar a API; o que ele recebeu prova que o texto chegou a ele (F3-06).
        FinanceAgent::fake(['Pode deixar.']);
        $bot = $this->bot();

        // 1ª chamada ao Telegram: "digitando…"; 2ª: a resposta do agente.
        $this->ouvir($bot, self::ADMIN, 'quanto a Maria deve?')
            ->assertReply('sendChatAction', ['action' => 'typing'], 0)
            ->assertReplyText('Pode deixar.', 1)
            ->assertCalled('sendMessage', 1);

        FinanceAgent::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, 'quanto a Maria deve?'));
        $this->assertSemLog();
    }

    public function test_comando_desconhecido_de_autorizado_nao_chama_a_ia(): void
    {
        FinanceAgent::fake()->preventStrayPrompts();
        $bot = $this->bot();

        $this->ouvir($bot, self::ADMIN, '/inexistente')
            ->assertReplyText(self::TEXTO_FALLBACK)
            ->assertCalled('sendMessage', 1);

        FinanceAgent::assertNeverPrompted();
    }

    public function test_meuid_de_autorizado_devolve_o_proprio_id(): void
    {
        $bot = $this->bot();

        $this->ouvir($bot, self::ADMIN, '/meuid')
            ->assertReplyText('Seu ID no Telegram: '.self::ADMIN)
            ->assertCalled('sendMessage', 1);

        $this->assertSemLog();
    }

    // ---------------------------------------------------------------------
    // Quem NÃO está autorizado: silêncio total + exatamente 1 log
    // ---------------------------------------------------------------------

    public function test_estranho_nao_recebe_resposta_ao_start(): void
    {
        $bot = $this->bot();

        $this->ouvir($bot, self::ESTRANHO, '/start')->assertNoReply();

        $this->assertAcessoNegado('fora_da_allowlist', self::ESTRANHO);
    }

    public function test_estranho_nao_recebe_resposta_a_ajuda(): void
    {
        $bot = $this->bot();

        $this->ouvir($bot, self::ESTRANHO, '/ajuda')->assertNoReply();

        $this->assertAcessoNegado('fora_da_allowlist', self::ESTRANHO);
    }

    public function test_estranho_com_texto_solto_fica_em_silencio_e_gera_um_unico_log(): void
    {
        $bot = $this->bot();

        // Nenhum handler casa com texto solto: só o fallback passa pelo porteiro.
        // Se ele disparasse junto com outro handler, o log sairia duplicado.
        $this->ouvir($bot, self::ESTRANHO, 'oi, tudo bem?')->assertNoReply();

        $this->assertAcessoNegado('fora_da_allowlist', self::ESTRANHO);
    }

    public function test_log_de_acesso_negado_nao_guarda_o_texto_da_mensagem(): void
    {
        $bot = $this->bot();
        $segredo = 'saldo-do-fulano-12345';

        $this->ouvir($bot, self::ESTRANHO, $segredo)->assertNoReply();

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn (string $mensagem, array $contexto): bool => ! str_contains(json_encode($contexto), $segredo)
                && array_keys($contexto) === ['motivo', 'from_id', 'chat_type', 'update_id']);
    }

    public function test_clique_de_botao_de_estranho_e_negado(): void
    {
        $bot = $this->bot();

        $this->conversarEm($bot, self::ESTRANHO, ChatType::PRIVATE)
            ->hearCallbackQueryData('a:00000000-0000-0000-0000-000000000000:ok')
            ->reply()
            ->assertNoReply();

        $this->assertAcessoNegado('fora_da_allowlist', self::ESTRANHO);
    }

    // ---------------------------------------------------------------------
    // /meuid: a única exceção ao silêncio
    // ---------------------------------------------------------------------

    public function test_estranho_pode_pedir_o_proprio_id_e_nao_gera_log(): void
    {
        $bot = $this->bot();

        $this->ouvir($bot, self::ESTRANHO, '/meuid')
            ->assertReplyText('Seu ID no Telegram: '.self::ESTRANHO)
            ->assertCalled('sendMessage', 1);

        $this->assertSemLog();
    }

    public function test_estranho_pode_pedir_o_id_com_o_sufixo_do_bot(): void
    {
        $bot = $this->bot();

        $this->ouvir($bot, self::ESTRANHO, '/meuid@algum_bot')
            ->assertReplyText('Seu ID no Telegram: '.self::ESTRANHO);

        $this->assertSemLog();
    }

    public function test_meuid_de_estranho_com_argumento_e_negado(): void
    {
        $bot = $this->bot();

        $this->ouvir($bot, self::ESTRANHO, '/meuid qualquer coisa')->assertNoReply();

        $this->assertAcessoNegado('fora_da_allowlist', self::ESTRANHO);
    }

    public function test_meuid_desligado_estranho_fica_em_silencio(): void
    {
        config(['financeiro.telegram.enable_meuid' => false]);
        $bot = $this->bot();

        $this->ouvir($bot, self::ESTRANHO, '/meuid')->assertNoReply();

        $this->assertAcessoNegado('fora_da_allowlist', self::ESTRANHO);
    }

    public function test_meuid_desligado_o_comando_nem_existe_para_autorizado(): void
    {
        config(['financeiro.telegram.enable_meuid' => false]);
        $bot = $this->bot();

        // Sem o comando registrado, cai no fallback, e nunca revela o ID.
        $this->ouvir($bot, self::ADMIN, '/meuid')->assertReplyText(self::TEXTO_FALLBACK);

        $this->assertSemLog();
    }

    // ---------------------------------------------------------------------
    // Só chat privado
    // ---------------------------------------------------------------------

    /** @return array<string, array{ChatType|string}> */
    public static function tiposDeChatNaoPrivados(): array
    {
        return [
            'grupo' => [ChatType::GROUP],
            'supergrupo' => [ChatType::SUPERGROUP],
            'canal' => [ChatType::CHANNEL],
            'sender (inline)' => [ChatType::SENDER],
            'tipo desconhecido' => ['tipo_que_o_enum_nao_conhece'],
        ];
    }

    #[DataProvider('tiposDeChatNaoPrivados')]
    public function test_chat_que_nao_e_privado_e_ignorado_ate_para_admin(ChatType|string $tipo): void
    {
        $bot = $this->bot();

        $this->ouvir($bot, self::ADMIN, '/start', $tipo)->assertNoReply();

        $esperado = $tipo instanceof ChatType ? $tipo->value : $tipo;
        $this->assertAcessoNegado('chat_nao_privado', self::ADMIN, $esperado);
    }

    public function test_estranho_pedindo_meuid_em_grupo_e_ignorado(): void
    {
        $bot = $this->bot();

        // A checagem de chat privado vem antes da exceção do /meuid.
        $this->ouvir($bot, self::ESTRANHO, '/meuid', ChatType::GROUP)->assertNoReply();

        $this->assertAcessoNegado('chat_nao_privado', self::ESTRANHO, 'group');
    }

    // ---------------------------------------------------------------------
    // Registro em telegram_users (F1-02): só autorizados viram registro
    // ---------------------------------------------------------------------

    public function test_admin_autorizado_e_registrado_com_perfil_e_papel(): void
    {
        $bot = $this->bot();

        $this->ouvir($bot, self::ADMIN, '/start', sobrenome: 'da Silva', username: 'fulano_teste')
            ->assertCalled('sendMessage', 1);

        $registro = TelegramUser::query()->where('telegram_id', self::ADMIN)->sole();
        $this->assertSame('Teste da Silva', $registro->name);
        $this->assertSame('fulano_teste', $registro->username);
        $this->assertSame(Role::Admin, $registro->role);
        $this->assertNotNull($registro->last_seen_at);
        $this->assertNull($registro->phone);
        $this->assertSame(1, TelegramUser::count());
    }

    public function test_viewer_e_registrado_como_viewer_e_sem_sobrenome_nem_username(): void
    {
        $bot = $this->bot();

        $this->ouvir($bot, self::VIEWER, '/ajuda');

        $registro = TelegramUser::query()->where('telegram_id', self::VIEWER)->sole();
        $this->assertSame(Role::Viewer, $registro->role);
        $this->assertSame('Teste', $registro->name);
        $this->assertNull($registro->username);
    }

    public function test_admin_fora_da_allowlist_tambem_e_registrado(): void
    {
        config(['financeiro.telegram.allowed_ids' => []]);
        $bot = $this->bot();

        $this->ouvir($bot, self::ADMIN, '/start');

        $this->assertSame(Role::Admin, TelegramUser::query()->where('telegram_id', self::ADMIN)->sole()->role);
    }

    public function test_segunda_mensagem_atualiza_o_mesmo_registro_em_vez_de_duplicar(): void
    {
        $bot = $this->bot();

        $this->travelTo('2026-12-10 10:00:00');
        $this->ouvir($bot, self::ADMIN, '/start', username: 'antigo');

        $this->travelTo('2026-12-10 10:05:00');
        $this->ouvir($bot, self::ADMIN, '/ajuda', sobrenome: 'Novo', username: 'novo');

        $registro = TelegramUser::query()->sole();
        $this->assertSame('2026-12-10 10:05:00', $registro->last_seen_at->toDateTimeString());
        $this->assertSame('Teste Novo', $registro->name);
        $this->assertSame('novo', $registro->username);
    }

    public function test_papel_gravado_acompanha_o_env(): void
    {
        $bot = $this->bot();

        $this->ouvir($bot, self::VIEWER, '/start');
        $this->assertSame(Role::Viewer, TelegramUser::query()->sole()->role);

        // O .env é a autoridade: promovido lá, o espelho do banco segue na próxima mensagem.
        config(['financeiro.telegram.admin_ids' => [self::ADMIN, self::VIEWER]]);
        $this->ouvir($bot, self::VIEWER, '/start');

        $this->assertSame(Role::Admin, TelegramUser::query()->sole()->role);
    }

    public function test_telefone_verificado_nao_e_apagado_pelo_registro(): void
    {
        TelegramUser::create([
            'telegram_id' => self::ADMIN,
            'role' => Role::Admin,
            'phone' => '5500000000000',
            'phone_verified_at' => '2026-12-01 09:00:00',
        ]);
        $bot = $this->bot();

        $this->ouvir($bot, self::ADMIN, '/start');

        $registro = TelegramUser::query()->sole();
        $this->assertSame('5500000000000', $registro->phone);
        $this->assertSame('2026-12-01 09:00:00', $registro->phone_verified_at->toDateTimeString());
    }

    public function test_estranho_nunca_vira_registro_nem_com_meuid(): void
    {
        $bot = $this->bot();

        $this->ouvir($bot, self::ESTRANHO, '/start');
        $this->ouvir($bot, self::ESTRANHO, 'oi, tudo bem?');
        $this->ouvir($bot, self::ESTRANHO, '/meuid')->assertReplyText('Seu ID no Telegram: '.self::ESTRANHO);

        $this->assertSame(0, TelegramUser::count());
    }

    public function test_chat_que_nao_e_privado_nao_gera_registro_nem_para_admin(): void
    {
        $bot = $this->bot();

        $this->ouvir($bot, self::ADMIN, '/start', ChatType::GROUP)->assertNoReply();

        $this->assertSame(0, TelegramUser::count());
    }

    public function test_falha_ao_registrar_o_perfil_e_reportada_mas_nao_bloqueia_a_resposta(): void
    {
        $bot = $this->bot();
        TelegramUser::creating(fn () => throw new RuntimeException('banco fora do ar'));

        // Registro é só anotação: o usuário autorizado continua sendo atendido.
        $this->ouvir($bot, self::ADMIN, '/start')
            ->assertReplyText('Financeiro no ar. Use /ajuda para ver o que eu faço.')
            ->assertCalled('sendMessage', 1);

        $this->assertSame(0, TelegramUser::count());
        Log::shouldHaveReceived('error')
            ->once()
            ->withArgs(fn (string $mensagem): bool => $mensagem === 'banco fora do ar');
    }
}
