<?php

namespace App\Telegram\Formatters;

use App\Domain\Actions\EntityChange;
use App\Domain\Enums\DecisionStatus;
use App\Domain\Enums\PendingStatus;
use App\Domain\Enums\PendingType;
use App\Domain\Services\DecisionResult;

/**
 * Os textos de como terminou um clique (✅ ❌ ✏️ 🔎): o aviso que aparece no alto da tela
 * ({@see self::toast()}) e a linha que fecha a mensagem do preview ({@see self::footer()}). Tudo
 * em **texto puro** (sem HTML): o rodapé é acrescentado ao texto original da mensagem, que o
 * Telegram devolve sem formatação, junto com as `entities` dela.
 *
 * Só olha para o {@see DecisionResult}; o `DecisionStatus` decide o que dizer. Não fala com o Telegram.
 */
final class DecisionText
{
    /** O que o ✏️ responde (o teclado só mostra o botão quando há quem entenda a resposta). */
    public const EDIT_HINT = 'Responda a esta mensagem com a correção, por exemplo: "é 2026".';

    public const UNREADABLE = 'Não consegui ler esta proposta. Faça o pedido de novo.';

    public const NOT_FOUND = 'Não encontrei essa proposta.';

    public const TRY_AGAIN = 'Não consegui concluir agora. Tente de novo em instantes.';

    /** Como termina uma proposta que venceu sem clique (rodapé no clique; mensagem inteira no `pending:expire`). */
    public const EXPIRED = '⌛ Esta proposta expirou sem confirmação. Faça o pedido de novo.';

    /** O máximo que o Telegram aceita num aviso (`answerCallbackQuery`). */
    private const TOAST_MAX = 200;

    /** Quanto do motivo de uma recusa cabe no rodapé da mensagem. */
    private const REASON_MAX = 300;

    private function __construct() {}

    /** O aviso curto do clique. */
    public static function toast(DecisionResult $result): string
    {
        return match ($result->status) {
            DecisionStatus::Confirmed => 'Confirmado ✅',
            DecisionStatus::Cancelled => 'Cancelado.',
            DecisionStatus::Refused => PreviewText::cut('Não gravei nada: '.($result->message ?? 'a proposta foi recusada.'), self::TOAST_MAX),
            DecisionStatus::Expired => 'Essa proposta expirou. Faça o pedido de novo.',
            DecisionStatus::AlreadyHandled => self::alreadyHandled($result),
            DecisionStatus::Forbidden, DecisionStatus::NotFound => self::NOT_FOUND,
        };
    }

    /** Se o aviso deve ser um alerta (com botão OK) em vez de sumir sozinho: só quando algo deu errado na gravação. */
    public static function alert(DecisionResult $result): bool
    {
        return $result->status === DecisionStatus::Refused;
    }

    /**
     * A linha que fecha a mensagem do preview (vai depois do texto original, separada por uma linha
     * em branco). `null` quando a mensagem **não deve ser editada**: clique repetido (a mensagem
     * já foi fechada pelo primeiro clique) e quem não pode saber que a proposta existe.
     */
    public static function footer(DecisionResult $result): ?string
    {
        return match ($result->status) {
            DecisionStatus::Confirmed => '✅ Confirmado: '.self::done($result).'.',
            DecisionStatus::Cancelled => '❌ Cancelado. Nada foi gravado.',
            DecisionStatus::Refused => '⛔ Não gravei nada: '.PreviewText::cut($result->message ?? 'a proposta foi recusada.', self::REASON_MAX),
            DecisionStatus::Expired => self::EXPIRED,
            DecisionStatus::AlreadyHandled, DecisionStatus::Forbidden, DecisionStatus::NotFound => null,
        };
    }

    private static function alreadyHandled(DecisionResult $result): string
    {
        return match ($result->pending?->status) {
            PendingStatus::Confirmed => 'Essa proposta já foi confirmada.',
            PendingStatus::Cancelled => 'Essa proposta já foi cancelada.',
            PendingStatus::Failed => 'Essa proposta foi recusada na gravação e está encerrada.',
            PendingStatus::Expired => 'Essa proposta expirou. Faça o pedido de novo.',
            default => 'Essa proposta já foi resolvida.',
        };
    }

    /** O que foi gravado, em português ("3 lançamentos gravados", "Devedor cadastrado"). */
    private static function done(DecisionResult $result): string
    {
        $count = count($result->changes);
        $type = $result->pending?->type;

        return match ($type) {
            PendingType::CreateMovements => self::count($count, 'lançamento gravado', 'lançamentos gravados'),
            PendingType::UpdateMovements => $count === 0
                ? 'nada mudou, os lançamentos já estavam assim'
                : self::count($count, 'lançamento alterado', 'lançamentos alterados'),
            PendingType::DeleteMovements => self::count($count, 'lançamento apagado', 'lançamentos apagados'),
            PendingType::CreateReceipts => self::count($count, 'recebimento registrado', 'recebimentos registrados'),
            PendingType::UpdateReceipts => $count === 0
                ? 'nada mudou, os recebimentos já estavam assim'
                : self::count($count, 'recebimento alterado', 'recebimentos alterados'),
            PendingType::DeleteReceipts => self::count($count, 'recebimento apagado', 'recebimentos apagados'),
            PendingType::CreateEntity, PendingType::RenameEntity, PendingType::ArchiveEntity, PendingType::UnarchiveEntity => self::entity($type, $result),
            PendingType::Undo => 'ação desfeita ('.self::count($count, 'linha revertida', 'linhas revertidas').')',
            null => 'alteração gravada',
        };
    }

    private static function entity(PendingType $type, DecisionResult $result): string
    {
        $change = $result->changes[0] ?? null;

        if (! $change instanceof EntityChange) {
            return 'alteração gravada';
        }

        $feminine = $change->kind->isFeminine();
        $verb = match ($type) {
            PendingType::CreateEntity => 'cadastrad',
            PendingType::RenameEntity => 'renomead',
            PendingType::ArchiveEntity => 'arquivad',
            default => 'desarquivad',
        };

        return $change->kind->label().' '.$verb.($feminine ? 'a' : 'o');
    }

    private static function count(int $count, string $one, string $many): string
    {
        return $count === 1 ? "1 {$one}" : "{$count} {$many}";
    }
}
