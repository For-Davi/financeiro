<?php

namespace Tests\Unit\Telegram;

use App\Models\PendingAction;
use App\Telegram\Formatters\Preview;
use App\Telegram\Keyboards\PendingButton;
use App\Telegram\Keyboards\PendingKeyboard;
use Illuminate\Support\Str;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Tests\TestCase;

/**
 * Os botões de uma proposta (F2-07): quais aparecem em cada caso e o `callback_data` de cada um
 * (limite de 64 bytes do Telegram). Sem banco e sem Telegram: só objetos.
 */
class PendingKeyboardTest extends TestCase
{
    private const ID = 'a1b2c3d4-0000-4000-8000-000000000001';

    private function preview(bool $truncated = false, bool $canConfirm = true): Preview
    {
        return new Preview('texto', ['texto'], $truncated, $canConfirm);
    }

    /**
     * Os botões como o Telegram os recebe: linhas de [texto, callback_data].
     *
     * @return list<list<array{0: string, 1: string}>>
     */
    private function linhas(InlineKeyboardMarkup $teclado): array
    {
        $json = json_decode(json_encode($teclado, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        return array_map(
            fn (array $linha): array => array_map(fn (array $botao): array => [$botao['text'], $botao['callback_data']], $linha),
            $json['inline_keyboard'],
        );
    }

    public function test_o_normal_e_confirmar_e_cancelar(): void
    {
        $this->assertSame([[
            ['✅ Confirmar', 'a:'.self::ID.':ok'],
            ['❌ Cancelar', 'a:'.self::ID.':no'],
        ]], $this->linhas(PendingKeyboard::make(self::ID, $this->preview())));
    }

    public function test_corrigir_so_aparece_quando_pedido_e_fica_no_meio(): void
    {
        $this->assertSame([[
            ['✅ Confirmar', 'a:'.self::ID.':ok'],
            ['✏️ Corrigir', 'a:'.self::ID.':ed'],
            ['❌ Cancelar', 'a:'.self::ID.':no'],
        ]], $this->linhas(PendingKeyboard::make(self::ID, $this->preview(), withEdit: true)));
    }

    public function test_proposta_com_erro_nao_tem_o_botao_de_confirmar(): void
    {
        $this->assertSame([[
            ['❌ Cancelar', 'a:'.self::ID.':no'],
        ]], $this->linhas(PendingKeyboard::make(self::ID, $this->preview(canConfirm: false))));

        $this->assertSame([[
            ['✏️ Corrigir', 'a:'.self::ID.':ed'],
            ['❌ Cancelar', 'a:'.self::ID.':no'],
        ]], $this->linhas(PendingKeyboard::make(self::ID, $this->preview(canConfirm: false), withEdit: true)), 'dá para corrigir uma proposta com erro');
    }

    public function test_ver_todas_so_aparece_quando_a_mensagem_foi_cortada_e_vai_em_outra_linha(): void
    {
        $this->assertSame([
            [
                ['✅ Confirmar', 'a:'.self::ID.':ok'],
                ['❌ Cancelar', 'a:'.self::ID.':no'],
            ],
            [
                ['🔎 Ver todas', 'a:'.self::ID.':all'],
            ],
        ], $this->linhas(PendingKeyboard::make(self::ID, $this->preview(truncated: true))));
    }

    public function test_aceita_a_propria_pendencia_no_lugar_do_id(): void
    {
        $pendencia = new PendingAction;
        $pendencia->id = self::ID;

        $this->assertSame(
            $this->linhas(PendingKeyboard::make(self::ID, $this->preview())),
            $this->linhas(PendingKeyboard::make($pendencia, $this->preview())),
        );
    }

    public function test_o_callback_data_cabe_nos_64_bytes_do_telegram_com_um_uuid_de_verdade(): void
    {
        $id = (string) Str::uuid7();

        foreach (PendingButton::cases() as $botao) {
            $dados = $botao->callbackData($id);

            $this->assertLessThanOrEqual(64, strlen($dados));
            $this->assertSame(36, strlen($id));
            $this->assertSame("a:{$id}:{$botao->value}", $dados);
        }
    }

    public function test_os_codigos_das_acoes_e_o_padrao_da_rota(): void
    {
        $this->assertSame(['ok', 'no', 'ed', 'all'], PendingButton::actions());
        $this->assertSame('a:{id}:{action}', PendingButton::ROUTE);
        $this->assertSame(1, preg_match('/^'.PendingButton::UUID_PATTERN.'$/', self::ID));
        $this->assertSame(1, preg_match('/^'.PendingButton::UUID_PATTERN.'$/', strtoupper(self::ID)), 'maiúsculas também');
        $this->assertSame(0, preg_match('/^'.PendingButton::UUID_PATTERN.'$/', 'não-é-uuid'));
    }
}
