<?php

namespace App\Domain\Enums;

/**
 * O tipo de problema que o `ProposalValidator` (F2-04) encontrou numa proposta, no vocabulário da
 * tabela da seção 7.1 do PROJETO.md. Quem consome (o preview, as tools) decide pelo código, não
 * pelo texto da mensagem. Cada código é, por natureza, **erro** (bloqueia a proposta) ou
 * **alerta** (aparece no preview e o usuário decide): {@see self::isError()}.
 */
enum IssueCode: string
{
    // ── erros ──────────────────────────────────────────────────────────────────
    /** Nada a fazer: lista vazia ou alteração sem nenhum campo. */
    case NothingToDo = 'nothing_to_do';
    /** Valor abaixo de R$ 0,01 (inclusive o total que não dá R$ 0,01 por parcela). */
    case ValueTooSmall = 'value_too_small';
    /** Quantidade de parcelas fora de 1–1000. */
    case QuantityOutOfRange = 'quantity_out_of_range';
    /** Algum período sairia do intervalo de anos 0001–9999. */
    case PeriodOutOfRange = 'period_out_of_range';
    /** Período exato pedido para mais de um lançamento (o certo é o deslocamento em meses). */
    case PeriodOnManyRows = 'period_on_many_rows';
    /** Devedor, origem ou categoria inexistente ou arquivado. */
    case EntityUnavailable = 'entity_unavailable';
    /** O escopo (IDs, grupo, intervalo de parcelas) não aponta para lançamentos/recebimentos ativos. */
    case ScopeUnavailable = 'scope_unavailable';
    /** O `/desfazer` não tem ação a desfazer (não é sua, não foi confirmada, já foi desfeita, não deixou linhas). */
    case UndoUnavailable = 'undo_unavailable';
    /** O que o `/desfazer` reverteria mudou depois da ação (outra alteração, entidade arquivada…). */
    case UndoConflict = 'undo_conflict';

    // ── alertas ────────────────────────────────────────────────────────────────
    /** Mais parcelas do que o usual (`warn_installments`). */
    case ManyInstallments = 'many_installments';
    /** Data mais à frente de hoje do que `max_future_days`. */
    case DateTooFarAhead = 'date_too_far_ahead';
    /** Período anterior ao mês da compra. */
    case PeriodBeforePurchase = 'period_before_purchase';
    /** Período a mais de `warn_months_ahead` meses à frente. */
    case PeriodTooFarAhead = 'period_too_far_ahead';
    /** Valor acima de `high_value`. */
    case HighValue = 'high_value';
    /** Parece o mesmo registro enviado duas vezes. */
    case PossibleDuplicate = 'possible_duplicate';

    public function isError(): bool
    {
        return ! $this->isWarning();
    }

    public function isWarning(): bool
    {
        return match ($this) {
            self::ManyInstallments,
            self::DateTooFarAhead,
            self::PeriodBeforePurchase,
            self::PeriodTooFarAhead,
            self::HighValue,
            self::PossibleDuplicate => true,
            default => false,
        };
    }
}
