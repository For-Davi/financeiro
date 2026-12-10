<?php

namespace App\Telegram\Keyboards;

use App\Models\PendingAction;
use App\Telegram\Formatters\Preview;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * Os botões que acompanham o preview de uma proposta:
 *
 *  - **✅ Confirmar** só existe quando a proposta pode ser confirmada (`Preview::$canConfirm`: sem
 *    erro de validação);
 *  - **✏️ Corrigir** só quando `$withEdit` é verdadeiro. A correção é por texto e quem a entende é o
 *    agente de IA (Fase 3): antes dele o botão prometeria o que o bot ainda não faz;
 *  - **❌ Cancelar** sempre;
 *  - **🔎 Ver todas** só quando a mensagem teve que cortar a tabela (`Preview::$truncated`).
 */
final class PendingKeyboard
{
    private function __construct() {}

    public static function make(PendingAction|string $pending, Preview $preview, bool $withEdit = false): InlineKeyboardMarkup
    {
        $id = $pending instanceof PendingAction ? (string) $pending->getKey() : $pending;

        $row = [];

        if ($preview->canConfirm) {
            $row[] = self::button('✅ Confirmar', PendingButton::Confirm, $id);
        }

        if ($withEdit) {
            $row[] = self::button('✏️ Corrigir', PendingButton::Edit, $id);
        }

        $row[] = self::button('❌ Cancelar', PendingButton::Cancel, $id);

        $markup = InlineKeyboardMarkup::make()->addRow(...$row);

        if ($preview->truncated) {
            $markup->addRow(self::button('🔎 Ver todas', PendingButton::ViewAll, $id));
        }

        return $markup;
    }

    private static function button(string $text, PendingButton $action, string $pendingId): InlineKeyboardButton
    {
        return InlineKeyboardButton::make($text, callback_data: $action->callbackData($pendingId));
    }
}
