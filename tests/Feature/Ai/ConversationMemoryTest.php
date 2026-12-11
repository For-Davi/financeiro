<?php

namespace Tests\Feature\Ai;

use App\Ai\Memory\ConversationMemory;
use App\Models\ConversationTurn;
use App\Models\TelegramUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\MessageRole;
use Tests\TestCase;

/**
 * F3-07: a memória curta da conversa ({@see ConversationMemory}). Banco `financeiro_test`, só dados fictícios.
 * Confere o que entra no histórico, a janela (quantidade e idade), o isolamento por pessoa e por chat, a poda e o corte.
 */
class ConversationMemoryTest extends TestCase
{
    use RefreshDatabase;

    private const CHAT = 5001;

    private ConversationMemory $memoria;

    private TelegramUser $ana;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->setDate(2026, 12, 10)->setTime(12, 0));

        config(['financeiro.ai.history_turns' => 10, 'financeiro.ai.history_minutes' => 120]);

        $this->memoria = new ConversationMemory;
        $this->ana = TelegramUser::factory()->admin()->create();
    }

    /** @return list<string> o conteúdo de cada mensagem da janela, na ordem */
    private function janela(?TelegramUser $quem = null, int $chat = self::CHAT): array
    {
        return array_map(fn ($m): string => (string) $m->content, $this->memoria->window($quem ?? $this->ana, $chat));
    }

    // ---------------------------------------------------------------------
    // o que sai da janela
    // ---------------------------------------------------------------------

    public function test_sem_conversa_a_janela_e_vazia(): void
    {
        $this->assertSame([], $this->memoria->window($this->ana, self::CHAT));
    }

    public function test_um_turno_volta_como_usuario_e_assistente_nessa_ordem(): void
    {
        $this->memoria->remember($this->ana, self::CHAT, 'lance 100 para a Beatriz', 'Preparei a proposta.');

        $mensagens = $this->memoria->window($this->ana, self::CHAT);

        $this->assertCount(2, $mensagens);
        $this->assertSame(MessageRole::User, $mensagens[0]->role);
        $this->assertSame('lance 100 para a Beatriz', $mensagens[0]->content);
        $this->assertInstanceOf(AssistantMessage::class, $mensagens[1]);
        $this->assertSame(MessageRole::Assistant, $mensagens[1]->role);
        $this->assertSame('Preparei a proposta.', $mensagens[1]->content);
    }

    public function test_os_turnos_saem_do_mais_antigo_para_o_mais_novo(): void
    {
        foreach (['um', 'dois', 'tres'] as $n) {
            $this->memoria->remember($this->ana, self::CHAT, "pergunta {$n}", "resposta {$n}");
        }

        $this->assertSame(
            ['pergunta um', 'resposta um', 'pergunta dois', 'resposta dois', 'pergunta tres', 'resposta tres'],
            $this->janela(),
        );
    }

    public function test_a_janela_sempre_alterna_usuario_e_assistente_e_comeca_pelo_usuario(): void
    {
        config(['financeiro.ai.history_turns' => 3]);

        foreach (range(1, 7) as $n) {
            $this->memoria->remember($this->ana, self::CHAT, "p{$n}", "r{$n}");
        }

        $papeis = array_map(fn ($m): string => $m->role->value, $this->memoria->window($this->ana, self::CHAT));

        $this->assertSame(['user', 'assistant', 'user', 'assistant', 'user', 'assistant'], $papeis);
    }

    // ---------------------------------------------------------------------
    // janela: quantidade
    // ---------------------------------------------------------------------

    public function test_so_os_ultimos_turnos_entram_na_janela(): void
    {
        config(['financeiro.ai.history_turns' => 3]);

        foreach (range(1, 5) as $n) {
            $this->memoria->remember($this->ana, self::CHAT, "p{$n}", "r{$n}");
        }

        $this->assertSame(['p3', 'r3', 'p4', 'r4', 'p5', 'r5'], $this->janela());
    }

    public function test_o_padrao_e_de_dez_turnos_e_duas_horas(): void
    {
        $this->assertSame(10, config('financeiro.ai.history_turns'));
        $this->assertSame(120, config('financeiro.ai.history_minutes'));
    }

    public function test_gravar_apaga_da_tabela_o_que_passou_da_janela(): void
    {
        config(['financeiro.ai.history_turns' => 3]);

        foreach (range(1, 6) as $n) {
            $this->memoria->remember($this->ana, self::CHAT, "p{$n}", "r{$n}");
        }

        $this->assertSame(['p4', 'p5', 'p6'], ConversationTurn::query()->orderBy('id')->pluck('user_text')->all());
    }

    public function test_com_zero_turnos_a_memoria_fica_desligada(): void
    {
        $this->memoria->remember($this->ana, self::CHAT, 'p1', 'r1');

        config(['financeiro.ai.history_turns' => 0]);

        $this->assertSame([], $this->memoria->window($this->ana, self::CHAT), 'desligada, nada volta');

        $this->memoria->remember($this->ana, self::CHAT, 'p2', 'r2');

        $this->assertSame(1, ConversationTurn::query()->count(), 'desligada, nada é gravado');
    }

    // ---------------------------------------------------------------------
    // janela: idade
    // ---------------------------------------------------------------------

    public function test_o_que_passou_do_prazo_nao_volta(): void
    {
        $this->memoria->remember($this->ana, self::CHAT, 'velha', 'resposta velha');

        $this->travel(121)->minutes();
        $this->memoria->remember($this->ana, self::CHAT, 'nova', 'resposta nova');

        $this->assertSame(['nova', 'resposta nova'], $this->janela());
    }

    public function test_no_limite_exato_do_prazo_ainda_conta_e_um_minuto_depois_nao(): void
    {
        $this->memoria->remember($this->ana, self::CHAT, 'p', 'r');

        $this->travel(120)->minutes();
        $this->assertSame(['p', 'r'], $this->janela(), 'com 120 minutos ainda vale');

        $this->travel(1)->minutes();
        $this->assertSame([], $this->janela(), 'com 121 minutos já não vale');
    }

    public function test_gravar_apaga_da_tabela_o_que_passou_do_prazo(): void
    {
        $this->memoria->remember($this->ana, self::CHAT, 'velha', 'resposta velha');

        $this->travel(3)->hours();
        $this->memoria->remember($this->ana, self::CHAT, 'nova', 'resposta nova');

        $this->assertSame(['nova'], ConversationTurn::query()->pluck('user_text')->all());
    }

    // ---------------------------------------------------------------------
    // isolamento
    // ---------------------------------------------------------------------

    public function test_cada_pessoa_so_ve_a_propria_conversa_mesmo_no_mesmo_chat(): void
    {
        $bia = TelegramUser::factory()->viewer()->create();

        $this->memoria->remember($this->ana, self::CHAT, 'da Ana', 'resposta para a Ana');
        $this->memoria->remember($bia, self::CHAT, 'da Bia', 'resposta para a Bia');

        $this->assertSame(['da Ana', 'resposta para a Ana'], $this->janela($this->ana));
        $this->assertSame(['da Bia', 'resposta para a Bia'], $this->janela($bia));
    }

    public function test_cada_chat_tem_a_sua_conversa(): void
    {
        $this->memoria->remember($this->ana, self::CHAT, 'no chat 1', 'r1');
        $this->memoria->remember($this->ana, self::CHAT + 1, 'no chat 2', 'r2');

        $this->assertSame(['no chat 1', 'r1'], $this->janela(chat: self::CHAT));
        $this->assertSame(['no chat 2', 'r2'], $this->janela(chat: self::CHAT + 1));
    }

    public function test_a_poda_de_uma_conversa_nao_mexe_nas_outras(): void
    {
        config(['financeiro.ai.history_turns' => 2]);
        $bia = TelegramUser::factory()->viewer()->create();

        $this->memoria->remember($bia, self::CHAT, 'da Bia', 'r');
        $this->memoria->remember($this->ana, self::CHAT + 1, 'da Ana em outro chat', 'r');

        foreach (range(1, 5) as $n) {
            $this->memoria->remember($this->ana, self::CHAT, "p{$n}", "r{$n}");
        }

        $this->assertSame(['da Bia', 'r'], $this->janela($bia));
        $this->assertSame(['da Ana em outro chat', 'r'], $this->janela(chat: self::CHAT + 1));
        $this->assertSame(['p4', 'r4', 'p5', 'r5'], $this->janela());
    }

    // ---------------------------------------------------------------------
    // o que se guarda
    // ---------------------------------------------------------------------

    public function test_texto_vazio_de_qualquer_lado_nao_e_guardado(): void
    {
        $this->memoria->remember($this->ana, self::CHAT, 'pergunta', '');
        $this->memoria->remember($this->ana, self::CHAT, '', 'resposta');
        $this->memoria->remember($this->ana, self::CHAT, "  \n ", "\t");

        $this->assertSame(0, ConversationTurn::query()->count());
    }

    public function test_espacos_das_pontas_saem_e_o_miolo_fica(): void
    {
        $this->memoria->remember($this->ana, self::CHAT, "  quanto a Beatriz\ndeve?  ", "\nResposta\n\nem duas partes.\n");

        $this->assertSame(["quanto a Beatriz\ndeve?", "Resposta\n\nem duas partes."], $this->janela());
    }

    public function test_texto_grande_e_cortado_com_reticencias_sem_partir_caractere(): void
    {
        $longo = str_repeat('ação ', 1000); // acentos: 2 bytes cada

        $this->memoria->remember($this->ana, self::CHAT, $longo, $longo);

        [$pessoa, $bot] = $this->janela();

        foreach ([$pessoa, $bot] as $guardado) {
            $this->assertSame(ConversationMemory::MAX_CHARS, mb_strlen($guardado));
            $this->assertStringEndsWith('…', $guardado);
            $this->assertTrue(mb_check_encoding($guardado, 'UTF-8'));
        }
    }

    public function test_texto_no_limite_exato_nao_e_cortado(): void
    {
        $exato = str_repeat('a', ConversationMemory::MAX_CHARS);

        $this->memoria->remember($this->ana, self::CHAT, $exato, $exato);

        $this->assertSame([$exato, $exato], $this->janela());
    }

    public function test_bytes_invalidos_sao_trocados_e_nao_quebram_a_gravacao(): void
    {
        $this->memoria->remember($this->ana, self::CHAT, "pergunta \xC3\x28 torta", 'resposta');

        [$pessoa] = $this->janela();

        $this->assertTrue(mb_check_encoding($pessoa, 'UTF-8'));
        $this->assertStringStartsWith('pergunta', $pessoa);
    }
}
