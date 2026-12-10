<?php

namespace Tests\Feature\Telegram;

use App\Domain\Enums\AmountMode;
use App\Domain\Enums\PendingStatus;
use App\Domain\Enums\PendingType;
use App\Domain\Proposals\CreateMovementsProposal;
use App\Domain\Proposals\CreateReceiptsProposal;
use App\Domain\Support\Money;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use App\Models\PendingAction;
use App\Models\Receipt;
use App\Telegram\Dev\DevCommandHandler;
use App\Telegram\Formatters\DecisionText;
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
 * Os comandos de desenvolvimento `/lancar` e `/receber` (F2-08), de ponta a ponta com o bot falso do
 * Nutgram e o banco `financeiro_test`: o texto vira proposta, a proposta vira pendência com preview e
 * botões, e o clique em ✅ grava. Nada sai para o Telegram de verdade; só nomes e IDs fictícios.
 */
class DevCommandsTest extends TestCase
{
    use InspectsTelegramCalls;
    use MakesPendingActions;
    use RefreshDatabase;

    private const VIEWER = 222;

    private const ESTRANHO = 333;

    private const FALLBACK = 'Ainda não entendo mensagens livres. Use /ajuda para ver os comandos.';

    /** O texto da mensagem do preview, como o Telegram o devolve no clique (o conteúdo não importa aqui). */
    private const TEXTO = "🧾 Lançar compra\n\nDevedor: Beatriz";

    private Member $beatriz;

    private Origin $nubank;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararServico();

        // Depois do prepararServico(): ele zera a lista de leitores. O bot só é resolvido (e o
        // routes/telegram.php lido) quando o teste pede `$this->bot()`, então estas chaves já valem.
        config([
            'financeiro.telegram.enable_dev_commands' => true,
            'financeiro.telegram.allowed_ids' => [self::VIEWER],
        ]);

        $this->beatriz = Member::factory()->create(['name' => 'Beatriz']);
        $this->nubank = Origin::factory()->create(['name' => 'Nubank']);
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

    /**
     * Manda o texto ao bot como `$usuario` (padrão: o admin). Sem bot passado, o Telegram "responde" ao
     * 1º envio com a mensagem 4242, como na vida real; com bot, o teste decide as respostas.
     */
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

    private function pendenciaUnica(): PendingAction
    {
        $this->assertSame(1, PendingAction::query()->count(), 'devia haver exatamente uma proposta');

        return PendingAction::query()->firstOrFail();
    }

    private function semPendencias(): void
    {
        $this->assertSame(0, PendingAction::query()->count(), 'nenhuma proposta devia ter sido criada');
    }

    /** O texto da 1ª mensagem que o bot mandou (a resposta ao comando). */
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
    // /lancar
    // ---------------------------------------------------------------------

    public function test_lancar_propoe_mostra_o_preview_com_botoes_e_nao_grava_nada(): void
    {
        $bot = $this->digitar('/lancar 10 beatriz nubank 2027-01');

        $pendencia = $this->pendenciaUnica();
        $this->assertSame(PendingType::CreateMovements, $pendencia->type);
        $this->assertSame(PendingStatus::Pending, $pendencia->status);
        $this->assertSame($this->autor->id, $pendencia->telegram_user_id);
        $this->assertSame(4242, $pendencia->message_id, 'guardou o message_id para poder editar depois');
        $this->assertSame(0, Movement::query()->count(), 'só propôs: quem grava é o ✅');

        $proposta = $pendencia->proposal();
        $this->assertInstanceOf(CreateMovementsProposal::class, $proposta);
        $this->assertCount(1, $proposta->purchases);

        $compra = $proposta->purchases[0];
        $this->assertSame($this->beatriz->id, $compra->memberId);
        $this->assertSame($this->nubank->id, $compra->originId);
        $this->assertNull($compra->categoryId);
        $this->assertSame(Money::of('10')->amount(), $compra->amount->amount());
        $this->assertSame(AmountMode::PerInstallment, $compra->mode);
        $this->assertSame(1, $compra->quantity);
        $this->assertSame('2027-01', $compra->firstPeriod->value());
        $this->assertSame('2026-12-10', $compra->dateBuy->toDateString(), 'a data da compra é hoje');

        $this->assertSame(['sendMessage'], $this->metodos($bot));
        $dados = $this->dadosDe($bot, 'sendMessage');
        $this->assertSame('HTML', $dados['parse_mode']);
        $this->assertStringContainsString('Beatriz', $dados['text']);
        $this->assertSame(["a:{$pendencia->id}:ok", "a:{$pendencia->id}:no"], $this->botoes($bot), 'sem ✏️: não há agente para entender a correção');
    }

    public function test_lancar_com_parcelas_e_total(): void
    {
        $this->digitar('/lancar 300 beatriz nubank 2027-01 3x total');

        $compra = $this->pendenciaUnica()->proposal()->purchases[0];
        $this->assertSame(Money::of('300')->amount(), $compra->amount->amount());
        $this->assertSame(AmountMode::Total, $compra->mode);
        $this->assertSame(3, $compra->quantity);
    }

    public function test_lancar_com_parcelas_sem_total_e_valor_por_parcela(): void
    {
        $this->digitar('/lancar 100 beatriz nubank 01/2027 12X');

        $compra = $this->pendenciaUnica()->proposal()->purchases[0];
        $this->assertSame(AmountMode::PerInstallment, $compra->mode);
        $this->assertSame(12, $compra->quantity);
        $this->assertSame('2027-01', $compra->firstPeriod->value(), 'a competência também aceita 01/2027');
    }

    public function test_lancar_entende_valor_em_formato_brasileiro(): void
    {
        $this->digitar('/lancar R$1.250,50 beatriz nubank 2027-01');

        $this->assertSame(Money::of('1250.50')->amount(), $this->pendenciaUnica()->proposal()->purchases[0]->amount->amount());
    }

    public function test_nome_com_espaco_vai_entre_aspas(): void
    {
        $ana = Member::factory()->create(['name' => 'Ana Paula']);

        $this->digitar('/lancar 10 "ana paula" nubank 2027-01');

        $this->assertSame($ana->id, $this->pendenciaUnica()->proposal()->purchases[0]->memberId);
    }

    public function test_nome_sem_acento_e_em_outra_caixa_resolve(): void
    {
        $joao = Member::factory()->create(['name' => 'João']);

        $this->digitar('/lancar 10 JOAO NUBANK 2027-01');

        $compra = $this->pendenciaUnica()->proposal()->purchases[0];
        $this->assertSame($joao->id, $compra->memberId);
        $this->assertSame($this->nubank->id, $compra->originId);
    }

    public function test_apelido_do_devedor_resolve(): void
    {
        $carlos = Member::factory()->withAliases('cacau')->create(['name' => 'Carlos']);

        $this->digitar('/lancar 10 cacau nubank 2027-01');

        $this->assertSame($carlos->id, $this->pendenciaUnica()->proposal()->purchases[0]->memberId);
    }

    public function test_lancar_sem_argumentos_so_mostra_o_uso(): void
    {
        $bot = $this->digitar('/lancar');

        $this->assertSame(['sendMessage'], $this->metodos($bot));
        $this->assertSame(DevCommandHandler::LANCAR_USAGE, $this->resposta($bot));
        $this->assertArrayNotHasKey('reply_markup', $this->dadosDe($bot, 'sendMessage'));
        $this->semPendencias();
    }

    public function test_faltando_dados_explica_e_mostra_o_uso(): void
    {
        $bot = $this->digitar('/lancar 10 beatriz nubank');

        $this->assertSame(
            "Faltam dados: preciso de valor, devedor, origem e competência.\n\n".DevCommandHandler::LANCAR_USAGE,
            $this->resposta($bot),
        );
        $this->semPendencias();
    }

    public function test_devedor_que_nao_existe_nao_e_inventado_nem_criado(): void
    {
        $bot = $this->digitar('/lancar 10 fulano nubank 2027-01');

        $this->assertStringStartsWith('Não achei nenhum devedor chamado "fulano".', $this->resposta($bot));
        $this->assertStringContainsString(DevCommandHandler::LANCAR_USAGE, $this->resposta($bot));
        $this->assertSame(1, Member::query()->count(), 'nenhum devedor novo');
        $this->semPendencias();
    }

    public function test_origem_que_nao_existe_e_avisada_no_feminino(): void
    {
        $bot = $this->digitar('/lancar 10 beatriz xpto 2027-01');

        $this->assertStringStartsWith('Não achei nenhuma origem chamada "xpto".', $this->resposta($bot));
        $this->semPendencias();
    }

    public function test_nome_parecido_nunca_resolve_sozinho_e_lista_os_candidatos(): void
    {
        $bot = $this->digitar('/lancar 10 bea nubank 2027-01');

        $this->assertStringStartsWith(
            sprintf('Não sei qual devedor você quis dizer com "bea": Beatriz (#%d). Digite o nome completo.', $this->beatriz->id),
            $this->resposta($bot),
        );
        $this->semPendencias();
    }

    public function test_nome_ambiguo_lista_todos_os_candidatos(): void
    {
        $clara = Member::factory()->create(['name' => 'Ana Clara']);
        $paula = Member::factory()->create(['name' => 'Ana Paula']);

        $bot = $this->digitar('/lancar 10 ana nubank 2027-01');

        $this->assertStringStartsWith(
            sprintf('Não sei qual devedor você quis dizer com "ana": Ana Clara (#%d), Ana Paula (#%d). Digite o nome completo.', $clara->id, $paula->id),
            $this->resposta($bot),
        );
        $this->semPendencias();
    }

    public function test_devedor_arquivado_nao_e_encontrado(): void
    {
        Member::factory()->archived()->create(['name' => 'Fulano']);

        $bot = $this->digitar('/lancar 10 fulano nubank 2027-01');

        $this->assertStringStartsWith('Não achei nenhum devedor chamado "fulano".', $this->resposta($bot));
        $this->semPendencias();
    }

    public function test_valor_que_nao_e_dinheiro_mostra_o_erro_do_parser_e_o_uso(): void
    {
        $bot = $this->digitar('/lancar abc beatriz nubank 2027-01');

        $this->assertStringStartsWith('Não entendi o valor "abc".', $this->resposta($bot));
        $this->assertStringContainsString(DevCommandHandler::LANCAR_USAGE, $this->resposta($bot));
        $this->semPendencias();
    }

    public function test_competencia_invalida_e_recusada(): void
    {
        $bot = $this->digitar('/lancar 10 beatriz nubank 2027-13');

        $this->assertStringContainsString(DevCommandHandler::LANCAR_USAGE, $this->resposta($bot));
        $this->semPendencias();
    }

    public function test_texto_sobrando_depois_da_competencia_e_recusado(): void
    {
        $bot = $this->digitar('/lancar 10 beatriz nubank 2027-01 abc');

        $this->assertStringStartsWith(
            'Não entendi "abc". Depois da competência só valem parcelas (3x) e a palavra total.',
            $this->resposta($bot),
        );
        $this->semPendencias();
    }

    public function test_aspas_abertas_sao_avisadas(): void
    {
        $bot = $this->digitar('/lancar 10 "beatriz nubank 2027-01');

        $this->assertStringStartsWith('Faltou fechar as aspas.', $this->resposta($bot));
        $this->semPendencias();
    }

    public function test_pedido_que_o_validador_recusa_nao_vira_proposta(): void
    {
        $bot = $this->digitar('/lancar 0 beatriz nubank 2027-01');

        $dados = $this->dadosDe($bot, 'sendMessage');
        $this->assertStringContainsString('Não consegui preparar esse pedido', $dados['text']);
        $this->assertSame('HTML', $dados['parse_mode']);
        $this->assertArrayNotHasKey('reply_markup', $dados, 'sem proposta não há botões');
        $this->semPendencias();
    }

    public function test_zero_parcelas_e_recusado_pelo_validador(): void
    {
        $bot = $this->digitar('/lancar 10 beatriz nubank 2027-01 0x');

        $this->assertStringContainsString('Não consegui preparar esse pedido', $this->resposta($bot));
        $this->semPendencias();
    }

    public function test_compra_muito_parcelada_ganha_o_botao_de_ver_tudo(): void
    {
        $bot = $this->digitar('/lancar 10 beatriz nubank 2027-01 300x');

        $pendencia = $this->pendenciaUnica();
        $this->assertSame(["a:{$pendencia->id}:ok", "a:{$pendencia->id}:no", "a:{$pendencia->id}:all"], $this->botoes($bot));
    }

    // ---------------------------------------------------------------------
    // o clique depois do comando: o fluxo inteiro
    // ---------------------------------------------------------------------

    public function test_confirmar_depois_do_lancar_grava_uma_vez_so(): void
    {
        $bot = $this->digitar('/lancar 300 beatriz nubank 2027-01 3x total');
        $pendencia = $this->pendenciaUnica();

        $this->clicar($bot, "a:{$pendencia->id}:ok");
        $auditorias = $this->totalDeAuditorias();
        $this->assertGreaterThan(0, $auditorias, 'a gravação foi auditada');

        $this->clicar($bot, "a:{$pendencia->id}:ok");

        $this->assertSame(3, Movement::query()->count(), 'três parcelas, gravadas uma vez');
        $this->assertSame(PendingStatus::Confirmed, $pendencia->fresh()->status);
        $this->assertSame($auditorias, $this->totalDeAuditorias(), 'o 2º clique não audita de novo');
        $this->assertSame(
            Money::of('300')->amount(),
            Movement::query()->get()->reduce(fn (Money $soma, Movement $m): Money => $soma->add(Money::of((string) $m->value)), Money::zero())->amount(),
        );
    }

    public function test_cancelar_depois_do_lancar_nao_grava_nada(): void
    {
        $bot = $this->digitar('/lancar 10 beatriz nubank 2027-01');
        $pendencia = $this->pendenciaUnica();

        $this->clicar($bot, "a:{$pendencia->id}:no");

        $this->assertSame(0, Movement::query()->count());
        $this->assertSame(PendingStatus::Cancelled, $pendencia->fresh()->status);
    }

    // ---------------------------------------------------------------------
    // /receber
    // ---------------------------------------------------------------------

    public function test_receber_propoe_e_confirmar_grava(): void
    {
        $bot = $this->digitar('/receber 300 beatriz 2026-12');

        $pendencia = $this->pendenciaUnica();
        $this->assertSame(PendingType::CreateReceipts, $pendencia->type);
        $this->assertSame(0, Receipt::query()->count());

        $proposta = $pendencia->proposal();
        $this->assertInstanceOf(CreateReceiptsProposal::class, $proposta);
        $recebimento = $proposta->receipts[0];
        $this->assertSame($this->beatriz->id, $recebimento->memberId);
        $this->assertSame(Money::of('300')->amount(), $recebimento->value->amount());
        $this->assertSame('2026-12', $recebimento->period->value());
        $this->assertSame('2026-12-10', $recebimento->dateReceipt->toDateString());
        $this->assertSame(["a:{$pendencia->id}:ok", "a:{$pendencia->id}:no"], $this->botoes($bot));

        $this->clicar($bot, "a:{$pendencia->id}:ok");

        $this->assertSame(1, Receipt::query()->count());
        $this->assertSame(PendingStatus::Confirmed, $pendencia->fresh()->status);
    }

    public function test_receber_sem_argumentos_mostra_o_uso(): void
    {
        $bot = $this->digitar('/receber');

        $this->assertSame(DevCommandHandler::RECEBER_USAGE, $this->resposta($bot));
        $this->semPendencias();
    }

    public function test_receber_com_numero_errado_de_dados_explica(): void
    {
        $bot = $this->digitar('/receber 300 beatriz');

        $this->assertSame(
            "Preciso de exatamente três dados: valor, devedor e competência.\n\n".DevCommandHandler::RECEBER_USAGE,
            $this->resposta($bot),
        );
        $this->semPendencias();
    }

    // ---------------------------------------------------------------------
    // quem pode, quando liga
    // ---------------------------------------------------------------------

    public function test_leitor_nao_consegue_propor(): void
    {
        $bot = $this->digitar('/lancar 10 beatriz nubank 2027-01', self::VIEWER);

        $this->assertSame('Só quem administra o bot pode pedir alterações.', $this->resposta($bot));
        $this->semPendencias();
    }

    public function test_estranho_continua_sem_resposta_nenhuma(): void
    {
        $bot = $this->bot();
        Log::spy();

        $this->digitar('/lancar 10 beatriz nubank 2027-01', self::ESTRANHO, $bot);

        $this->assertSame([], $this->metodos($bot));
        $this->semPendencias();
    }

    public function test_desligado_o_comando_nao_existe_e_cai_no_fallback(): void
    {
        config(['financeiro.telegram.enable_dev_commands' => false]);

        $bot = $this->digitar('/lancar 10 beatriz nubank 2027-01');

        $this->assertSame(self::FALLBACK, $this->resposta($bot));
        $this->semPendencias();
    }

    public function test_comando_com_sufixo_nao_e_confundido_com_o_lancar(): void
    {
        $bot = $this->digitar('/lancarxyz 10 beatriz nubank 2027-01');

        $this->assertSame(self::FALLBACK, $this->resposta($bot));
        $this->semPendencias();
    }

    public function test_o_ajuda_lista_os_comandos_de_teste_so_quando_ligados(): void
    {
        $ligado = $this->resposta($this->digitar('/ajuda'));

        $this->assertStringContainsString('/lancar', $ligado);
        $this->assertStringContainsString('/receber', $ligado);
    }

    public function test_o_ajuda_nao_menciona_os_comandos_de_teste_quando_desligados(): void
    {
        config(['financeiro.telegram.enable_dev_commands' => false]);

        $desligado = $this->resposta($this->digitar('/ajuda'));

        $this->assertStringNotContainsString('/lancar', $desligado);
        $this->assertStringNotContainsString('/receber', $desligado);
    }

    // ---------------------------------------------------------------------
    // robustez
    // ---------------------------------------------------------------------

    public function test_falha_do_telegram_ao_enviar_o_preview_e_reportada_e_nao_derruba(): void
    {
        Exceptions::fake();
        $bot = $this->bot();

        // O 1º envio (o preview) é recusado; o 2º (o aviso ao usuário) passa.
        $bot->willReceive(['error_code' => 400, 'description' => 'Bad Request: chat not found'], ok: false);

        $this->digitar('/lancar 10 beatriz nubank 2027-01', bot: $bot);

        Exceptions::assertReportedCount(1);
        $this->assertSame(DecisionText::TRY_AGAIN, $this->dadosDe($bot, 'sendMessage', 1)['text']);
        $this->assertSame(PendingStatus::Pending, $this->pendenciaUnica()->status, 'a proposta segue gravada e vence sozinha');
    }
}
