<?php

namespace Tests\Feature\Telegram;

use App\Domain\Enums\PendingStatus;
use App\Domain\Enums\PendingType;
use App\Domain\Proposals\DeleteMovementsProposal;
use App\Domain\Proposals\DeleteReceiptsProposal;
use App\Domain\Proposals\UpdateMovementsProposal;
use App\Domain\Proposals\UpdateReceiptsProposal;
use App\Domain\Support\Money;
use App\Models\Category;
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
 * Os comandos de desenvolvimento `/editar` e `/apagar` (F2-08, segunda parte), de ponta a ponta com o bot
 * falso do Nutgram e o banco `financeiro_test`: o texto vira proposta, a proposta vira pendência com
 * preview e botões, e o clique em ✅ grava. O alvo é sempre uma lista de IDs. Nada sai para o Telegram de
 * verdade; só nomes e IDs fictícios.
 */
class DevChangeCommandsTest extends TestCase
{
    use InspectsTelegramCalls;
    use MakesPendingActions;
    use RefreshDatabase;

    private const VIEWER = 222;

    private const ESTRANHO = 333;

    private const FALLBACK = 'Ainda não entendo mensagens livres. Use /ajuda para ver os comandos.';

    /** O texto da mensagem do preview, como o Telegram o devolve no clique (o conteúdo não importa aqui). */
    private const TEXTO = "✏️ Alterar lançamento\n\nDevedor: Beatriz";

    private Member $beatriz;

    private Member $anaPaula;

    private Origin $nubank;

    private Origin $itau;

    private Category $mercado;

    /** @var list<int> as 3 parcelas de R$ 100,00 do mesmo grupo, na ordem 1/3, 2/3, 3/3 (2027-01 a 2027-03) */
    private array $ids;

    private Receipt $recebimento;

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
        $this->anaPaula = Member::factory()->create(['name' => 'Ana Paula']);
        $this->nubank = Origin::factory()->create(['name' => 'Nubank']);
        $this->itau = Origin::factory()->create(['name' => 'Itaú']);
        $this->mercado = Category::factory()->create(['name' => 'Mercado']);

        $this->ids = Movement::factory()
            ->for($this->beatriz)->for($this->nubank)->for($this->mercado)
            ->installments(3, '2027-01')
            ->create(['value' => '100.00', 'date_buy' => '2026-12-10', 'description' => null])
            ->pluck('id')->all();

        $this->recebimento = Receipt::factory()->for($this->beatriz)->create([
            'value' => '300.00',
            'period' => '2026-12',
            'date_receipt' => '2026-12-10',
            'description' => null,
        ]);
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

    /** A proposta de alterar lançamentos que o comando guardou. */
    private function edicaoDeLancamentos(): UpdateMovementsProposal
    {
        $proposta = $this->pendenciaUnica()->proposal();
        $this->assertInstanceOf(UpdateMovementsProposal::class, $proposta);

        return $proposta;
    }

    private function dinheiro(mixed $valor): string
    {
        return Money::of((string) $valor)->amount();
    }

    // ---------------------------------------------------------------------
    // /editar lançamentos
    // ---------------------------------------------------------------------

    public function test_editar_propoe_mostra_o_preview_com_botoes_e_nao_grava_nada(): void
    {
        $id = $this->ids[0];

        $bot = $this->digitar("/editar {$id} valor 120");

        $pendencia = $this->pendenciaUnica();
        $this->assertSame(PendingType::UpdateMovements, $pendencia->type);
        $this->assertSame(PendingStatus::Pending, $pendencia->status);
        $this->assertSame($this->autor->id, $pendencia->telegram_user_id);
        $this->assertSame(4242, $pendencia->message_id, 'guardou o message_id para poder editar depois');
        $this->assertSame($this->dinheiro('100'), $this->dinheiro(Movement::findOrFail($id)->value), 'só propôs: quem grava é o ✅');

        $proposta = $this->edicaoDeLancamentos();
        $this->assertSame([$id], $proposta->ids);
        $this->assertSame($this->dinheiro('120'), $proposta->patch->get('value')->amount());
        $this->assertFalse($proposta->patch->has('origin_id'), 'só o que foi pedido entra no patch');

        $this->assertSame(['sendMessage'], $this->metodos($bot));
        $dados = $this->dadosDe($bot, 'sendMessage');
        $this->assertSame('HTML', $dados['parse_mode']);
        $this->assertStringContainsString('Beatriz', $dados['text']);
        $this->assertSame(["a:{$pendencia->id}:ok", "a:{$pendencia->id}:no"], $this->botoes($bot), 'sem ✏️: não há agente para entender a correção');
    }

    public function test_confirmar_depois_do_editar_grava_uma_vez_so(): void
    {
        $id = $this->ids[1];
        $bot = $this->digitar("/editar {$id} valor 120");
        $pendencia = $this->pendenciaUnica();

        $this->clicar($bot, "a:{$pendencia->id}:ok");
        $auditorias = $this->totalDeAuditorias();
        $this->assertGreaterThan(0, $auditorias, 'a gravação foi auditada');

        $this->clicar($bot, "a:{$pendencia->id}:ok");

        $this->assertSame($this->dinheiro('120'), $this->dinheiro(Movement::findOrFail($id)->value));
        $this->assertSame($this->dinheiro('100'), $this->dinheiro(Movement::findOrFail($this->ids[0])->value), 'só a linha pedida mudou');
        $this->assertSame(PendingStatus::Confirmed, $pendencia->fresh()->status);
        $this->assertSame($auditorias, $this->totalDeAuditorias(), 'o 2º clique não audita de novo');
    }

    public function test_cancelar_depois_do_editar_nao_muda_nada(): void
    {
        $id = $this->ids[0];
        $bot = $this->digitar("/editar {$id} valor 120");
        $pendencia = $this->pendenciaUnica();

        $this->clicar($bot, "a:{$pendencia->id}:no");

        $this->assertSame($this->dinheiro('100'), $this->dinheiro(Movement::findOrFail($id)->value));
        $this->assertSame(PendingStatus::Cancelled, $pendencia->fresh()->status);
    }

    public function test_editar_varios_campos_de_uma_vez(): void
    {
        $id = $this->ids[0];

        $this->digitar("/editar {$id} valor R\$1.250,50 data 05/12/2026 competencia 02/2027 devedor \"ana paula\" origem itau categoria mercado descricao \"compra de natal\"");

        $patch = $this->edicaoDeLancamentos()->patch;
        $this->assertSame($this->dinheiro('1250.50'), $patch->get('value')->amount());
        $this->assertSame('2026-12-05', $patch->get('date_buy')->toDateString());
        $this->assertSame('2027-02', $patch->get('period')->value());
        $this->assertSame($this->anaPaula->id, $patch->get('member_id'));
        $this->assertSame($this->itau->id, $patch->get('origin_id'));
        $this->assertSame($this->mercado->id, $patch->get('category_id'));
        $this->assertSame('compra de natal', $patch->get('description'));
    }

    public function test_o_nome_do_campo_vale_sem_acento_em_qualquer_caixa_e_periodo_e_apelido_de_competencia(): void
    {
        $id = $this->ids[0];

        $this->digitar("/editar {$id} Descrição teste PERÍODO 2027-02");

        $patch = $this->edicaoDeLancamentos()->patch;
        $this->assertSame('teste', $patch->get('description'));
        $this->assertSame('2027-02', $patch->get('period')->value());
    }

    public function test_o_id_aceita_o_jogo_da_velha_e_a_palavra_lancamento(): void
    {
        $this->digitar("/editar lançamento #{$this->ids[0]} #{$this->ids[1]} valor 50");

        $this->assertSame([$this->ids[0], $this->ids[1]], $this->edicaoDeLancamentos()->ids);
    }

    public function test_aspas_bonitas_do_celular_tambem_valem(): void
    {
        $this->digitar("/editar {$this->ids[0]} descricao “compra de natal”");

        $this->assertSame('compra de natal', $this->edicaoDeLancamentos()->patch->get('description'));
    }

    public function test_deslocar_varias_parcelas_mantem_o_intervalo_entre_elas(): void
    {
        $bot = $this->digitar('/editar '.implode(' ', $this->ids).' deslocar +1');
        $pendencia = $this->pendenciaUnica();

        $this->assertSame(1, $this->edicaoDeLancamentos()->patch->get('shift_months'));

        $this->clicar($bot, "a:{$pendencia->id}:ok");

        $this->assertSame(
            ['2027-02', '2027-03', '2027-04'],
            Movement::query()->whereKey($this->ids)->orderBy('id')->pluck('period')->all(),
        );
    }

    public function test_deslocar_aceita_numero_negativo(): void
    {
        $this->digitar('/editar '.implode(' ', $this->ids).' deslocar -1');

        $this->assertSame(-1, $this->edicaoDeLancamentos()->patch->get('shift_months'));
    }

    public function test_origem_categoria_e_descricao_podem_ser_limpas(): void
    {
        $id = $this->ids[0];

        $this->digitar("/editar {$id} origem - categoria nenhuma descricao vazio");

        $patch = $this->edicaoDeLancamentos()->patch;
        $this->assertTrue($patch->has('origin_id'));
        $this->assertNull($patch->get('origin_id'));
        $this->assertTrue($patch->has('category_id'));
        $this->assertNull($patch->get('category_id'));
        $this->assertTrue($patch->has('description'));
        $this->assertNull($patch->get('description'));
    }

    public function test_confirmar_o_editar_aplica_todos_os_campos(): void
    {
        $id = $this->ids[0];
        $bot = $this->digitar("/editar {$id} valor 80 origem itau categoria - descricao \"ajustado\"");

        $this->clicar($bot, 'a:'.$this->pendenciaUnica()->id.':ok');

        $linha = Movement::findOrFail($id);
        $this->assertSame($this->dinheiro('80'), $this->dinheiro($linha->value));
        $this->assertSame($this->itau->id, $linha->origin_id);
        $this->assertNull($linha->category_id);
        $this->assertSame('ajustado', $linha->description);
        $this->assertSame($this->beatriz->id, $linha->member_id, 'o que não foi pedido continua igual');
    }

    // ---------------------------------------------------------------------
    // /editar: o que o comando recusa antes de propor
    // ---------------------------------------------------------------------

    public function test_editar_sem_argumentos_so_mostra_o_uso(): void
    {
        $bot = $this->digitar('/editar');

        $this->assertSame(DevCommandHandler::EDITAR_USAGE, $this->resposta($bot));
        $this->semPendencias();
    }

    public function test_editar_sem_dizer_o_que_mudar_explica(): void
    {
        $bot = $this->digitar("/editar {$this->ids[0]}");

        $this->assertSame(
            "Diga o que mudar: um campo e o novo valor (ex.: valor 120).\n\n".DevCommandHandler::EDITAR_USAGE,
            $this->resposta($bot),
        );
        $this->semPendencias();
    }

    public function test_editar_sem_id_pede_o_id(): void
    {
        $bot = $this->digitar('/editar valor 120');

        $this->assertSame(
            "Faltou o ID: informe o número (#id) de cada lançamento.\n\n".DevCommandHandler::EDITAR_USAGE,
            $this->resposta($bot),
        );
        $this->semPendencias();
    }

    public function test_campo_que_nao_existe_lista_os_campos_validos(): void
    {
        $bot = $this->digitar("/editar {$this->ids[0]} cor azul");

        $this->assertStringStartsWith(
            'Não sei editar "cor" em lançamento. Campos: valor, data, competencia, deslocar, devedor, origem, categoria, descricao.',
            $this->resposta($bot),
        );
        $this->semPendencias();
    }

    public function test_campo_repetido_e_recusado(): void
    {
        $bot = $this->digitar("/editar {$this->ids[0]} valor 10 valor 20");

        $this->assertStringStartsWith('O campo "valor" apareceu duas vezes.', $this->resposta($bot));
        $this->semPendencias();
    }

    public function test_campo_sem_valor_avisa(): void
    {
        $bot = $this->digitar("/editar {$this->ids[0]} valor 10 origem");

        $this->assertStringStartsWith('Faltou o novo valor depois de "origem".', $this->resposta($bot));
        $this->semPendencias();
    }

    public function test_valor_que_nao_e_dinheiro_mostra_o_erro_do_parser_e_o_uso(): void
    {
        $bot = $this->digitar("/editar {$this->ids[0]} valor abc");

        $this->assertStringContainsString('abc', $this->resposta($bot));
        $this->assertStringContainsString(DevCommandHandler::EDITAR_USAGE, $this->resposta($bot));
        $this->semPendencias();
    }

    public function test_data_e_competencia_invalidas_sao_recusadas(): void
    {
        $this->assertStringContainsString('Não entendi a data "31/02/2026"', $this->resposta($this->digitar("/editar {$this->ids[0]} data 31/02/2026")));
        $this->assertStringContainsString('2027-13', $this->resposta($this->digitar("/editar {$this->ids[0]} competencia 2027-13")));
        $this->semPendencias();
    }

    public function test_deslocar_com_texto_que_nao_e_numero_e_recusado(): void
    {
        $bot = $this->digitar("/editar {$this->ids[0]} deslocar um");

        $this->assertStringStartsWith('Não entendi "um" como número de meses.', $this->resposta($bot));
        $this->semPendencias();
    }

    public function test_competencia_e_deslocar_juntos_sao_recusados(): void
    {
        $bot = $this->digitar("/editar {$this->ids[0]} competencia 2027-02 deslocar 1");

        $this->assertSame('Informe o novo período ou o deslocamento em meses, não os dois.', $this->resposta($bot));
        $this->semPendencias();
    }

    public function test_id_zero_e_recusado(): void
    {
        $bot = $this->digitar('/editar 0 valor 10');

        $this->assertStringStartsWith('O ID tem que ser um número maior que zero.', $this->resposta($bot));
        $this->semPendencias();
    }

    public function test_devedor_que_nao_existe_nao_e_inventado_nem_criado(): void
    {
        $bot = $this->digitar("/editar {$this->ids[0]} devedor fulano");

        $this->assertStringStartsWith('Não achei nenhum devedor chamado "fulano".', $this->resposta($bot));
        $this->assertSame(0, Member::query()->where('name', 'like', '%fulano%')->count());
        $this->semPendencias();
    }

    public function test_origem_parecida_nunca_resolve_sozinha_e_lista_os_candidatos(): void
    {
        $bot = $this->digitar("/editar {$this->ids[0]} origem nubanc");

        $this->assertStringContainsString(sprintf('Nubank (#%d)', $this->nubank->id), $this->resposta($bot));
        $this->assertStringContainsString('Digite o nome completo.', $this->resposta($bot));
        $this->semPendencias();
    }

    public function test_aspas_abertas_sao_avisadas(): void
    {
        $bot = $this->digitar("/editar {$this->ids[0]} descricao \"sem fechar");

        $this->assertStringStartsWith('Faltou fechar as aspas.', $this->resposta($bot));
        $this->semPendencias();
    }

    // ---------------------------------------------------------------------
    // /editar: o que o validador recusa
    // ---------------------------------------------------------------------

    public function test_lancamento_que_nao_existe_nao_vira_proposta(): void
    {
        $bot = $this->digitar('/editar 99999999 valor 10');

        $dados = $this->dadosDe($bot, 'sendMessage');
        $this->assertStringContainsString('Não consegui preparar esse pedido', $dados['text']);
        $this->assertStringContainsString('#99999999', $dados['text']);
        $this->assertSame('HTML', $dados['parse_mode']);
        $this->assertArrayNotHasKey('reply_markup', $dados, 'sem proposta não há botões');
        $this->semPendencias();
    }

    public function test_lancamento_ja_apagado_nao_vira_proposta(): void
    {
        $apagado = Movement::factory()->for($this->beatriz)->deleted()->create();

        $bot = $this->digitar("/editar {$apagado->id} valor 10");

        $this->assertStringContainsString('Não consegui preparar esse pedido', $this->resposta($bot));
        $this->semPendencias();
    }

    public function test_valor_zero_e_recusado_pelo_validador(): void
    {
        $bot = $this->digitar("/editar {$this->ids[0]} valor 0");

        $this->assertStringContainsString('Não consegui preparar esse pedido', $this->resposta($bot));
        $this->semPendencias();
    }

    // ---------------------------------------------------------------------
    // /editar recebimento
    // ---------------------------------------------------------------------

    public function test_editar_recebimento_propoe_e_confirmar_grava(): void
    {
        $id = $this->recebimento->id;
        $bot = $this->digitar("/editar recebimento {$id} valor 250 data 01/12/2026 competencia 2026-11 devedor \"ana paula\" descricao ajuste");

        $pendencia = $this->pendenciaUnica();
        $this->assertSame(PendingType::UpdateReceipts, $pendencia->type);
        $this->assertSame($this->dinheiro('300'), $this->dinheiro(Receipt::findOrFail($id)->value), 'só propôs');

        $proposta = $pendencia->proposal();
        $this->assertInstanceOf(UpdateReceiptsProposal::class, $proposta);
        $this->assertSame([$id], $proposta->ids);
        $this->assertSame($this->dinheiro('250'), $proposta->patch->get('value')->amount());
        $this->assertSame('2026-12-01', $proposta->patch->get('date_receipt')->toDateString());
        $this->assertSame('2026-11', $proposta->patch->get('period')->value());
        $this->assertSame($this->anaPaula->id, $proposta->patch->get('member_id'));
        $this->assertSame('ajuste', $proposta->patch->get('description'));
        $this->assertSame(["a:{$pendencia->id}:ok", "a:{$pendencia->id}:no"], $this->botoes($bot));

        $this->clicar($bot, "a:{$pendencia->id}:ok");

        $recebimento = Receipt::findOrFail($id);
        $this->assertSame($this->dinheiro('250'), $this->dinheiro($recebimento->value));
        $this->assertSame('2026-11', $recebimento->period);
        $this->assertSame('2026-12-01', $recebimento->date_receipt->toDateString());
        $this->assertSame($this->anaPaula->id, $recebimento->member_id);
        $this->assertSame('ajuste', $recebimento->description);
    }

    public function test_recebimento_nao_tem_origem_nem_categoria_nem_deslocar(): void
    {
        $id = $this->recebimento->id;

        $this->assertStringStartsWith(
            'Não sei editar "origem" em recebimento. Campos: valor, data, competencia, devedor, descricao.',
            $this->resposta($this->digitar("/editar recebimento {$id} origem nubank")),
        );
        $this->assertStringContainsString('"deslocar"', $this->resposta($this->digitar("/editar recebimento {$id} deslocar 1")));
        $this->semPendencias();
    }

    public function test_editar_recebimento_sem_id_pede_o_id_de_recebimento(): void
    {
        $bot = $this->digitar('/editar recebimento valor 10');

        $this->assertStringStartsWith('Faltou o ID: informe o número (#id) de cada recebimento.', $this->resposta($bot));
        $this->semPendencias();
    }

    public function test_recebimento_que_nao_existe_nao_vira_proposta(): void
    {
        $bot = $this->digitar('/editar recebimento 99999999 valor 10');

        $this->assertStringContainsString('Não consegui preparar esse pedido', $this->resposta($bot));
        $this->semPendencias();
    }

    // ---------------------------------------------------------------------
    // /apagar
    // ---------------------------------------------------------------------

    public function test_apagar_propoe_mostra_o_preview_com_botoes_e_nao_apaga_nada(): void
    {
        $bot = $this->digitar('/apagar '.implode(' ', $this->ids));

        $pendencia = $this->pendenciaUnica();
        $this->assertSame(PendingType::DeleteMovements, $pendencia->type);
        $this->assertSame(PendingStatus::Pending, $pendencia->status);
        $this->assertSame(4242, $pendencia->message_id);
        $this->assertSame(3, Movement::query()->count(), 'só propôs: quem apaga é o ✅');

        $proposta = $pendencia->proposal();
        $this->assertInstanceOf(DeleteMovementsProposal::class, $proposta);
        $this->assertSame($this->ids, $proposta->ids);

        $dados = $this->dadosDe($bot, 'sendMessage');
        $this->assertSame('HTML', $dados['parse_mode']);
        $this->assertStringContainsString('Apagar 3 lançamentos', $dados['text']);
        $this->assertSame(["a:{$pendencia->id}:ok", "a:{$pendencia->id}:no"], $this->botoes($bot));
    }

    public function test_confirmar_depois_do_apagar_apaga_uma_vez_so_e_nada_sai_do_banco(): void
    {
        $bot = $this->digitar('/apagar '.implode(' ', $this->ids));
        $pendencia = $this->pendenciaUnica();

        $this->clicar($bot, "a:{$pendencia->id}:ok");
        $auditorias = $this->totalDeAuditorias();
        $this->assertGreaterThan(0, $auditorias);

        $this->clicar($bot, "a:{$pendencia->id}:ok");

        $this->assertSame(0, Movement::query()->count());
        $this->assertSame(3, Movement::query()->withTrashed()->count(), 'soft delete: as linhas continuam no banco');
        $this->assertSame(PendingStatus::Confirmed, $pendencia->fresh()->status);
        $this->assertSame($auditorias, $this->totalDeAuditorias(), 'o 2º clique não audita de novo');
    }

    public function test_cancelar_depois_do_apagar_nao_apaga_nada(): void
    {
        $bot = $this->digitar('/apagar '.implode(' ', $this->ids));
        $pendencia = $this->pendenciaUnica();

        $this->clicar($bot, "a:{$pendencia->id}:no");

        $this->assertSame(3, Movement::query()->count());
        $this->assertSame(PendingStatus::Cancelled, $pendencia->fresh()->status);
    }

    public function test_apagar_so_uma_parcela_deixa_as_outras(): void
    {
        $bot = $this->digitar("/apagar #{$this->ids[1]}");

        $this->clicar($bot, 'a:'.$this->pendenciaUnica()->id.':ok');

        $this->assertSame([$this->ids[0], $this->ids[2]], Movement::query()->orderBy('id')->pluck('id')->all());
    }

    public function test_apagar_id_repetido_conta_uma_vez_so(): void
    {
        $this->digitar("/apagar {$this->ids[0]} {$this->ids[0]} #{$this->ids[0]}");

        $this->assertSame([$this->ids[0]], $this->pendenciaUnica()->proposal()->ids);
    }

    public function test_apagar_recebimento_propoe_e_confirmar_apaga(): void
    {
        $id = $this->recebimento->id;
        $bot = $this->digitar("/apagar recebimento {$id}");

        $pendencia = $this->pendenciaUnica();
        $this->assertSame(PendingType::DeleteReceipts, $pendencia->type);
        $this->assertInstanceOf(DeleteReceiptsProposal::class, $pendencia->proposal());
        $this->assertSame([$id], $pendencia->proposal()->ids);
        $this->assertSame(1, Receipt::query()->count(), 'só propôs');

        $this->clicar($bot, "a:{$pendencia->id}:ok");

        $this->assertSame(0, Receipt::query()->count());
        $this->assertSame(1, Receipt::query()->withTrashed()->count(), 'soft delete');
        $this->assertSame(3, Movement::query()->count(), 'os lançamentos não foram tocados');
    }

    public function test_apagar_sem_argumentos_so_mostra_o_uso(): void
    {
        $bot = $this->digitar('/apagar');

        $this->assertSame(DevCommandHandler::APAGAR_USAGE, $this->resposta($bot));
        $this->semPendencias();
    }

    public function test_apagar_sem_id_pede_o_id(): void
    {
        $bot = $this->digitar('/apagar recebimento');

        $this->assertSame(
            "Faltou o ID: informe o número (#id) de cada recebimento.\n\n".DevCommandHandler::APAGAR_USAGE,
            $this->resposta($bot),
        );
        $this->semPendencias();
    }

    public function test_apagar_com_texto_depois_dos_ids_explica(): void
    {
        $bot = $this->digitar("/apagar {$this->ids[0]} todas");

        $this->assertStringStartsWith('Não entendi "todas". Depois do /apagar só vão os IDs', $this->resposta($bot));
        $this->assertSame(3, Movement::query()->count());
        $this->semPendencias();
    }

    public function test_apagar_com_ids_separados_por_virgula_explica_em_vez_de_adivinhar(): void
    {
        $bot = $this->digitar('/apagar 1,2');

        $this->assertStringStartsWith('Faltou o ID', $this->resposta($bot));
        $this->semPendencias();
    }

    public function test_apagar_lancamento_que_nao_existe_nao_vira_proposta(): void
    {
        $bot = $this->digitar('/apagar 99999999');

        $this->assertStringContainsString('Não consegui preparar esse pedido', $this->resposta($bot));
        $this->semPendencias();
    }

    public function test_apagar_um_lancamento_que_ja_foi_apagado_nao_vira_proposta(): void
    {
        Movement::query()->whereKey($this->ids[0])->delete();

        $bot = $this->digitar("/apagar {$this->ids[0]}");

        $this->assertStringContainsString('Não consegui preparar esse pedido', $this->resposta($bot));
        $this->semPendencias();
    }

    // ---------------------------------------------------------------------
    // junto com o /desfazer: o ciclo completo
    // ---------------------------------------------------------------------

    public function test_apagar_e_desfazer_devolve_as_parcelas(): void
    {
        $bot = $this->digitar('/apagar '.implode(' ', $this->ids));
        $this->clicar($bot, 'a:'.$this->pendenciaUnica()->id.':ok');
        $this->assertSame(0, Movement::query()->count());

        $this->travel(1)->minutes();
        $bot = $this->digitar('/desfazer');
        $desfazer = PendingAction::query()->where('type', PendingType::Undo->value)->firstOrFail();
        $this->clicar($bot, "a:{$desfazer->id}:ok");

        $this->assertSame($this->ids, Movement::query()->orderBy('id')->pluck('id')->all(), 'as mesmas linhas voltaram');
    }

    public function test_editar_e_desfazer_volta_o_valor_anterior(): void
    {
        $id = $this->ids[0];
        $bot = $this->digitar("/editar {$id} valor 120 descricao novo");
        $this->clicar($bot, 'a:'.$this->pendenciaUnica()->id.':ok');
        $this->assertSame($this->dinheiro('120'), $this->dinheiro(Movement::findOrFail($id)->value));

        $this->travel(1)->minutes();
        $bot = $this->digitar('/desfazer');
        $desfazer = PendingAction::query()->where('type', PendingType::Undo->value)->firstOrFail();
        $this->clicar($bot, "a:{$desfazer->id}:ok");

        $linha = Movement::findOrFail($id);
        $this->assertSame($this->dinheiro('100'), $this->dinheiro($linha->value));
        $this->assertNull($linha->description);
    }

    // ---------------------------------------------------------------------
    // quem pode, quando liga
    // ---------------------------------------------------------------------

    public function test_leitor_nao_consegue_propor_nem_editar_nem_apagar(): void
    {
        $editar = $this->digitar("/editar {$this->ids[0]} valor 10", self::VIEWER);
        $this->assertSame('Só quem administra o bot pode pedir alterações.', $this->resposta($editar));

        $apagar = $this->digitar("/apagar {$this->ids[0]}", self::VIEWER);
        $this->assertSame('Só quem administra o bot pode pedir alterações.', $this->resposta($apagar));

        $this->semPendencias();
        $this->assertSame(3, Movement::query()->count());
    }

    public function test_estranho_continua_sem_resposta_nenhuma(): void
    {
        $bot = $this->bot();
        Log::spy();

        $this->digitar("/editar {$this->ids[0]} valor 10", self::ESTRANHO, $bot);
        $this->assertSame([], $this->metodos($bot));

        $this->digitar("/apagar {$this->ids[0]}", self::ESTRANHO, $bot);
        $this->assertSame([], $this->metodos($bot));

        $this->semPendencias();
    }

    public function test_desligados_os_comandos_nao_existem_e_caem_no_fallback(): void
    {
        config(['financeiro.telegram.enable_dev_commands' => false]);

        $this->assertSame(self::FALLBACK, $this->resposta($this->digitar("/editar {$this->ids[0]} valor 10")));
        $this->assertSame(self::FALLBACK, $this->resposta($this->digitar("/apagar {$this->ids[0]}")));
        $this->semPendencias();
    }

    public function test_comando_com_sufixo_nao_e_confundido_com_editar_nem_apagar(): void
    {
        $this->assertSame(self::FALLBACK, $this->resposta($this->digitar("/editarxyz {$this->ids[0]} valor 10")));
        $this->assertSame(self::FALLBACK, $this->resposta($this->digitar("/apagarxyz {$this->ids[0]}")));
        $this->semPendencias();
    }

    public function test_o_ajuda_lista_editar_e_apagar_so_quando_ligados(): void
    {
        $ligado = $this->resposta($this->digitar('/ajuda'));
        $this->assertStringContainsString('/editar', $ligado);
        $this->assertStringContainsString('/apagar', $ligado);

        config(['financeiro.telegram.enable_dev_commands' => false]);

        $desligado = $this->resposta($this->digitar('/ajuda'));
        $this->assertStringNotContainsString('/editar', $desligado);
        $this->assertStringNotContainsString('/apagar', $desligado);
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

        $this->digitar("/apagar {$this->ids[0]}", bot: $bot);

        Exceptions::assertReportedCount(1);
        $this->assertSame(DecisionText::TRY_AGAIN, $this->dadosDe($bot, 'sendMessage', 1)['text']);
        $this->assertSame(PendingStatus::Pending, $this->pendenciaUnica()->status, 'a proposta segue gravada e vence sozinha');
    }
}
