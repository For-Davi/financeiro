<?php

namespace Tests\Feature\Telegram;

use App\Domain\Actions\NewEntity;
use App\Domain\Enums\DecisionStatus;
use App\Domain\Enums\PendingStatus;
use App\Domain\Enums\PendingType;
use App\Domain\Proposals\CreateEntityProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\UndoProposal;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Member;
use App\Models\Movement;
use App\Models\PendingAction;
use App\Models\TelegramUser;
use App\Telegram\Formatters\DecisionText;
use App\Telegram\Handlers\DesfazerHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Properties\UpdateType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\User\User;
use SergiX44\Nutgram\Testing\FakeNutgram;
use Tests\Feature\Domain\Concerns\MakesPendingActions;
use Tests\Feature\Telegram\Concerns\InspectsTelegramCalls;
use Tests\TestCase;

/**
 * O comando `/desfazer` (F2-09, rodada 2), de ponta a ponta com o bot falso do Nutgram e o banco
 * `financeiro_test`: o comando propõe desfazer a última ação confirmada, o preview mostra o que será
 * revertido e o clique em ✅ reverte. Nada sai para o Telegram de verdade; só nomes e IDs fictícios.
 *
 * Os comandos de desenvolvimento ficam **desligados** (o padrão) para provar que o `/desfazer` não
 * depende da chave `TELEGRAM_ENABLE_DEV_COMMANDS`.
 */
class DesfazerCommandTest extends TestCase
{
    use InspectsTelegramCalls;
    use MakesPendingActions;
    use RefreshDatabase;

    private const VIEWER = 222;

    private const ESTRANHO = 333;

    /** O texto da mensagem do preview, como o Telegram o devolve no clique (o conteúdo não importa aqui). */
    private const TEXTO = "↩️ Desfazer a última ação\n\nAção: Lançamentos gravados";

    private Member $beatriz;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararServico();

        // Depois do prepararServico(): ele zera a lista de leitores.
        config([
            'financeiro.telegram.enable_dev_commands' => false,
            'financeiro.telegram.allowed_ids' => [self::VIEWER],
        ]);

        $this->beatriz = Member::factory()->create(['name' => 'Beatriz']);
    }

    // ---------------------------------------------------------------------
    // apoio
    // ---------------------------------------------------------------------

    private function conversar(FakeNutgram $bot, int $usuario): FakeNutgram
    {
        $user = new User;
        $user->id = $usuario;
        $user->is_bot = false;
        $user->first_name = 'Teste';

        $chat = new Chat;
        $chat->id = $usuario;
        $chat->type = ChatType::PRIVATE;

        return $bot->setCommonUser($user)->setCommonChat($chat);
    }

    /** Manda o texto ao bot como `$usuario` (padrão: o admin). O Telegram "responde" ao 1º envio com a mensagem 4242. */
    private function digitar(string $texto, ?int $usuario = null, ?FakeNutgram $bot = null): FakeNutgram
    {
        if ($bot === null) {
            $bot = $this->bot();
            $bot->willReceivePartial(['message_id' => 4242]);
        }

        return $this->conversar($bot, $usuario ?? $this->autor->telegram_id)->hearText($texto)->reply();
    }

    /** Clica num botão da mensagem enviada, como o admin. */
    private function clicar(FakeNutgram $bot, string $dados): FakeNutgram
    {
        return $this->conversar($bot, $this->autor->telegram_id)
            ->hearUpdateType(UpdateType::CALLBACK_QUERY, [
                'message' => [
                    'message_id' => 4242,
                    'from' => [],
                    'date' => 1703892479,
                    'text' => self::TEXTO,
                ],
                'data' => $dados,
            ])
            ->reply();
    }

    /** Propõe e confirma como o autor (pelo serviço); passa 1 minuto depois, para as ações terem horários diferentes. */
    private function confirmar(Proposal $proposta): PendingAction
    {
        $pendencia = $this->propor($proposta);
        $resultado = $this->servico->confirm($pendencia->id, $this->autor->telegram_id);

        $this->assertSame(DecisionStatus::Confirmed, $resultado->status, (string) $resultado->message);
        $this->travel(1)->minutes();

        return $pendencia->fresh();
    }

    /** A única proposta de desfazer que o comando criou. */
    private function propostaDeDesfazer(): PendingAction
    {
        $propostas = PendingAction::query()->where('type', PendingType::Undo->value)->get();
        $this->assertCount(1, $propostas, 'devia haver exatamente uma proposta de desfazer');

        return $propostas->first();
    }

    /** O ID da ação que a proposta de desfazer reverteria. */
    private function alvoDe(PendingAction $pendencia): string
    {
        $proposta = $pendencia->proposal();
        $this->assertInstanceOf(UndoProposal::class, $proposta);

        return $proposta->targetId;
    }

    private function semPropostaDeDesfazer(): void
    {
        $this->assertSame(0, PendingAction::query()->where('type', PendingType::Undo->value)->count(), 'nenhuma proposta de desfazer devia ter sido criada');
    }

    private function resposta(FakeNutgram $bot): string
    {
        return $this->dadosDe($bot, 'sendMessage')['text'];
    }

    /** @return list<string> o `callback_data` dos botões da mensagem enviada, na ordem */
    private function botoes(FakeNutgram $bot): array
    {
        $teclado = $this->decodificar($this->dadosDe($bot, 'sendMessage')['reply_markup']);

        return array_merge(...array_map(
            fn (array $linha): array => array_map(fn (array $botao): string => $botao['callback_data'], $linha),
            $teclado['inline_keyboard'],
        ));
    }

    // ---------------------------------------------------------------------
    // o caminho feliz
    // ---------------------------------------------------------------------

    public function test_desfazer_propoe_mostra_o_preview_e_nao_reverte_nada(): void
    {
        $alvo = $this->confirmar($this->propostaDeLancar($this->beatriz, '100', 3));

        $bot = $this->digitar('/desfazer');

        $pendencia = $this->propostaDeDesfazer();
        $this->assertSame(PendingStatus::Pending, $pendencia->status);
        $this->assertSame($this->autor->id, $pendencia->telegram_user_id);
        $this->assertSame(4242, $pendencia->message_id, 'guardou o message_id para poder editar depois');
        $this->assertSame(3, Movement::query()->count(), 'só propôs: quem reverte é o ✅');

        $proposta = $pendencia->proposal();
        $this->assertInstanceOf(UndoProposal::class, $proposta);
        $this->assertSame($alvo->id, $proposta->targetId);
        $this->assertSame($this->autor->id, $proposta->authorId);

        $this->assertSame(['sendMessage'], $this->metodos($bot));
        $dados = $this->dadosDe($bot, 'sendMessage');
        $this->assertSame('HTML', $dados['parse_mode']);
        $this->assertStringContainsString('Desfazer a última ação', $dados['text']);
        $this->assertStringContainsString('Lançamentos gravados', $dados['text']);
        $this->assertStringContainsString('<b>Total:</b> R$ 300,00 · 3 linhas', $dados['text']);
        $this->assertSame(["a:{$pendencia->id}:ok", "a:{$pendencia->id}:no"], $this->botoes($bot), 'sem ✏️: desfazer não se corrige por texto');
    }

    public function test_confirmar_o_desfazer_reverte_e_fecha_a_mensagem(): void
    {
        $alvo = $this->confirmar($this->propostaDeLancar($this->beatriz, '100', 3));
        $bot = $this->digitar('/desfazer');
        $pendencia = $this->propostaDeDesfazer();

        $this->clicar($bot, "a:{$pendencia->id}:ok");

        $this->assertSame(0, Movement::query()->count(), 'as 3 parcelas foram apagadas');
        $this->assertSame(3, Movement::query()->withTrashed()->count(), 'nada sai do banco: soft delete');
        $this->assertSame(PendingStatus::Confirmed, $pendencia->fresh()->status);
        $this->assertSame(PendingStatus::Confirmed, $alvo->fresh()->status, 'a ação original segue confirmada');
        $this->assertSame(3, AuditLog::query()->where('action', 'undo')->count());

        $edicao = $this->dadosDe($bot, 'editMessageText');
        $this->assertStringContainsString(self::TEXTO, $edicao['text']);
        $this->assertStringContainsString('✅ Confirmado: ação desfeita (3 linhas revertidas).', $edicao['text']);
    }

    public function test_clicar_duas_vezes_no_confirmar_desfaz_uma_vez_so(): void
    {
        $this->confirmar($this->propostaDeLancar($this->beatriz, '100', 2));
        $bot = $this->digitar('/desfazer');
        $pendencia = $this->propostaDeDesfazer();

        $this->clicar($bot, "a:{$pendencia->id}:ok");
        $auditorias = $this->totalDeAuditorias();

        $this->clicar($bot, "a:{$pendencia->id}:ok");

        $this->assertSame(0, Movement::query()->count());
        $this->assertSame($auditorias, $this->totalDeAuditorias(), 'o 2º clique não audita de novo');
        $this->assertSame(2, AuditLog::query()->where('action', 'undo')->count());
    }

    public function test_cancelar_o_desfazer_nao_reverte_nada(): void
    {
        $this->confirmar($this->propostaDeLancar($this->beatriz, '100', 3));
        $bot = $this->digitar('/desfazer');
        $pendencia = $this->propostaDeDesfazer();

        $this->clicar($bot, "a:{$pendencia->id}:no");

        $this->assertSame(3, Movement::query()->count());
        $this->assertSame(PendingStatus::Cancelled, $pendencia->fresh()->status);
        $this->assertSame(0, AuditLog::query()->where('action', 'undo')->count());
    }

    public function test_depois_de_cancelar_da_para_pedir_de_novo(): void
    {
        $this->confirmar($this->propostaDeLancar($this->beatriz, '100'));
        $bot = $this->digitar('/desfazer');
        $this->clicar($bot, 'a:'.$this->propostaDeDesfazer()->id.':no');

        $this->digitar('/desfazer');

        $this->assertSame(2, PendingAction::query()->where('type', PendingType::Undo->value)->count());
    }

    public function test_cada_desfazer_volta_uma_acao_a_mais(): void
    {
        $primeira = $this->confirmar(new CreateEntityProposal(NewEntity::category('Alfa')));
        $segunda = $this->confirmar(new CreateEntityProposal(NewEntity::category('Beta')));

        $bot = $this->digitar('/desfazer');
        $this->assertSame($segunda->id, $this->alvoDe($this->propostaDeDesfazer()), 'a mais recente primeiro');
        $this->clicar($bot, 'a:'.$this->propostaDeDesfazer()->id.':ok');
        $this->assertNotNull(Category::query()->where('name', 'Beta')->firstOrFail()->archived_at);
        $this->assertNull(Category::query()->where('name', 'Alfa')->firstOrFail()->archived_at);

        $this->travel(1)->minutes();
        $bot = $this->digitar('/desfazer');

        $propostas = PendingAction::query()->where('type', PendingType::Undo->value)->orderBy('created_at')->orderBy('id')->get();
        $this->assertCount(2, $propostas);
        $this->assertSame($primeira->id, $this->alvoDe($propostas->last()), 'agora a anterior');
        $this->assertStringContainsString('Cadastro', $this->resposta($bot));
    }

    // ---------------------------------------------------------------------
    // quando não há o que desfazer ou não dá
    // ---------------------------------------------------------------------

    public function test_sem_nenhuma_acao_avisa_e_nao_cria_proposta(): void
    {
        $bot = $this->digitar('/desfazer');

        $this->assertSame(['sendMessage'], $this->metodos($bot));
        $this->assertSame(DesfazerHandler::NOTHING, $this->resposta($bot));
        $this->assertArrayNotHasKey('reply_markup', $this->dadosDe($bot, 'sendMessage'));
        $this->assertSame(0, PendingAction::query()->count());
    }

    public function test_acao_so_proposta_ou_cancelada_nao_conta(): void
    {
        $this->propor($this->propostaDeLancar($this->beatriz));
        $cancelada = $this->propor($this->propostaDeLancar($this->beatriz));
        $this->servico->cancel($cancelada->id, $this->autor->telegram_id);

        $bot = $this->digitar('/desfazer');

        $this->assertSame(DesfazerHandler::NOTHING, $this->resposta($bot));
    }

    public function test_depois_de_desfeita_nao_ha_mais_nada_para_desfazer(): void
    {
        $this->confirmar($this->propostaDeLancar($this->beatriz, '100'));
        $bot = $this->digitar('/desfazer');
        $this->clicar($bot, 'a:'.$this->propostaDeDesfazer()->id.':ok');
        $this->travel(1)->minutes();

        $segundo = $this->digitar('/desfazer');

        $this->assertSame(DesfazerHandler::NOTHING, $this->resposta($segundo));
        $this->assertSame(1, PendingAction::query()->where('type', PendingType::Undo->value)->count(), 'só o primeiro desfazer existe');
    }

    public function test_so_desfaz_as_acoes_do_proprio_usuario(): void
    {
        $outro = $this->outroAdmin();
        $dele = $this->propor(new CreateEntityProposal(NewEntity::category('Dele')), $outro);
        $this->servico->confirm($dele->id, $outro->telegram_id);

        $bot = $this->digitar('/desfazer');

        $this->assertSame(DesfazerHandler::NOTHING, $this->resposta($bot));
        $this->semPropostaDeDesfazer();
        $this->assertNull(Category::query()->where('name', 'Dele')->firstOrFail()->archived_at);
    }

    public function test_linha_que_mudou_depois_da_acao_recusa_e_explica_sem_criar_proposta(): void
    {
        $this->confirmar($this->propostaDeLancar($this->beatriz, '100'));
        Movement::query()->firstOrFail()->update(['value' => '77.00']);

        $bot = $this->digitar('/desfazer');

        $dados = $this->dadosDe($bot, 'sendMessage');
        $this->assertSame('HTML', $dados['parse_mode']);
        $this->assertStringContainsString('Não consegui preparar esse pedido', $dados['text']);
        $this->assertStringContainsString('mudou depois dessa ação', $dados['text']);
        $this->assertArrayNotHasKey('reply_markup', $dados, 'sem proposta não há botões');
        $this->semPropostaDeDesfazer();
        $this->assertSame(1, Movement::query()->count(), 'nada foi revertido');
    }

    public function test_mudanca_entre_o_pedido_e_o_clique_recusa_na_gravacao_sem_reverter_nada(): void
    {
        $this->confirmar($this->propostaDeLancar($this->beatriz, '100', 2));
        $bot = $this->digitar('/desfazer');
        $pendencia = $this->propostaDeDesfazer();

        // Depois do preview, alguém altera uma das parcelas: desfazer perderia essa mudança.
        Movement::query()->orderBy('id')->firstOrFail()->update(['value' => '55.00']);

        $this->clicar($bot, "a:{$pendencia->id}:ok");

        $this->assertSame(2, Movement::query()->count(), 'todas ou nenhuma: nenhuma parcela foi apagada');
        $this->assertSame(PendingStatus::Failed, $pendencia->fresh()->status);
        $this->assertSame(0, AuditLog::query()->where('action', 'undo')->count());
        $this->assertStringContainsString('mudou depois dessa ação', $this->dadosDe($bot, 'editMessageText')['text']);
    }

    // ---------------------------------------------------------------------
    // quem pode, quando liga
    // ---------------------------------------------------------------------

    public function test_leitor_nao_consegue_pedir(): void
    {
        $this->confirmar($this->propostaDeLancar($this->beatriz, '100'));

        $bot = $this->digitar('/desfazer', self::VIEWER);

        $this->assertSame(DesfazerHandler::ADMIN_ONLY, $this->resposta($bot));
        $this->semPropostaDeDesfazer();
        $this->assertSame(1, Movement::query()->count());
    }

    public function test_estranho_continua_sem_resposta_nenhuma(): void
    {
        $this->confirmar($this->propostaDeLancar($this->beatriz, '100'));
        $bot = $this->bot();
        Log::spy();

        $this->digitar('/desfazer', self::ESTRANHO, $bot);

        $this->assertSame([], $this->metodos($bot));
        $this->semPropostaDeDesfazer();
    }

    public function test_leitor_nao_clica_no_confirmar_de_uma_proposta_do_admin(): void
    {
        $this->confirmar($this->propostaDeLancar($this->beatriz, '100'));
        $bot = $this->digitar('/desfazer');
        $pendencia = $this->propostaDeDesfazer();

        // O leitor tem o botão na tela (por exemplo, num chat encaminhado) mas não é o autor.
        $this->conversar($bot, self::VIEWER)
            ->hearUpdateType(UpdateType::CALLBACK_QUERY, [
                'message' => ['message_id' => 4242, 'from' => [], 'date' => 1703892479, 'text' => self::TEXTO],
                'data' => "a:{$pendencia->id}:ok",
            ])
            ->reply();

        $this->assertSame(1, Movement::query()->count());
        $this->assertSame(PendingStatus::Pending, $pendencia->fresh()->status);
    }

    public function test_funciona_com_os_comandos_de_desenvolvimento_desligados(): void
    {
        $this->assertFalse((bool) config('financeiro.telegram.enable_dev_commands'));
        $this->confirmar($this->propostaDeLancar($this->beatriz, '100'));

        $bot = $this->digitar('/desfazer');

        $this->assertStringContainsString('Desfazer a última ação', $this->resposta($bot));
    }

    public function test_o_ajuda_lista_o_desfazer(): void
    {
        $bot = $this->digitar('/ajuda');

        $this->assertStringContainsString('/desfazer', $this->resposta($bot));
    }

    // ---------------------------------------------------------------------
    // robustez
    // ---------------------------------------------------------------------

    public function test_falha_do_telegram_ao_enviar_o_preview_e_reportada_e_nao_derruba(): void
    {
        $this->confirmar($this->propostaDeLancar($this->beatriz, '100'));
        Exceptions::fake();
        $bot = $this->bot();

        // O 1º envio (o preview) é recusado; o 2º (o aviso ao usuário) passa.
        $bot->willReceive(['error_code' => 400, 'description' => 'Bad Request: chat not found'], ok: false);

        $this->digitar('/desfazer', bot: $bot);

        Exceptions::assertReportedCount(1);
        $this->assertSame(DecisionText::TRY_AGAIN, $this->dadosDe($bot, 'sendMessage', 1)['text']);
        $this->assertSame(PendingStatus::Pending, $this->propostaDeDesfazer()->status, 'a proposta segue gravada e vence sozinha');
        $this->assertSame(1, Movement::query()->count());
    }

    private function outroAdmin(): TelegramUser
    {
        $outro = TelegramUser::factory()->admin()->create();
        $this->tornarAdmin($outro);
        config(['financeiro.telegram.allowed_ids' => [self::VIEWER]]);

        return $outro;
    }
}
