<?php

namespace App\Domain\Legacy;

/**
 * Tipos de dado suspeito encontrados ao importar o legado. "Suspeito" = foi importado
 * (como está ou como NULL), mas merece um olhar humano: o importador nunca corrige sozinho.
 */
enum SuspectType: string
{
    case PaydayInvalid = 'payday_invalido';
    case PeriodImplausible = 'periodo_implausivel';
    case PeriodBeforePurchase = 'periodo_antes_da_compra';
    case DateInvalid = 'data_ilegivel';
    case InstallmentEmpty = 'parcela_vazia';
    case InstallmentInvalid = 'parcela_invalida';
    case InstallmentWithoutGroup = 'parcela_sem_grupo';
    case GroupIdInvalid = 'group_id_invalido';
    case ValueNotPositive = 'valor_nao_positivo';
    case OrphanReference = 'referencia_orfa';

    public function label(): string
    {
        return match ($this) {
            self::PaydayInvalid => 'Vencimento (payday) fora de 1–31; importado como NULL',
            self::PeriodImplausible => 'Período com ano implausível; importado como está',
            self::PeriodBeforePurchase => 'Período anterior ao mês da compra; importado como está',
            self::DateInvalid => 'Data ilegível; importada como NULL',
            self::InstallmentEmpty => 'Parcela em branco; importada como NULL',
            self::InstallmentInvalid => 'Parcela fora do formato i/N; importada como está',
            self::InstallmentWithoutGroup => 'Parcela i/N sem group_id (não dá para reagrupar); importada avulsa',
            self::GroupIdInvalid => 'group_id que não é UUID; importado como NULL',
            self::ValueNotPositive => 'Valor zero ou negativo; importado como está',
            self::OrphanReference => 'Referência a registro inexistente; importada como NULL',
        };
    }

    /** O que fazer com este tipo de suspeito (texto do relatório). */
    public function advice(): string
    {
        return match ($this) {
            self::PaydayInvalid => 'O vencimento ficou em branco (NULL). Informe o dia certo (1–31) da origem; o saldo não depende dele.',
            self::PeriodImplausible => 'Provável erro de digitação na competência. Confira no painel antigo e corrija: enquanto estiver errada, '
                .'o lançamento não aparece no mês certo nem entra no saldo dele.',
            self::PeriodBeforePurchase => 'A competência é anterior ao mês da compra. Pode ser intencional; confira.',
            self::DateInvalid => 'A data original era ilegível e ficou em branco (NULL). Preencha a data certa se ela importar.',
            self::InstallmentEmpty => 'A parcela estava em branco e virou NULL. Nada a fazer se a compra não era parcelada.',
            self::InstallmentInvalid => 'A parcela não está no formato i/N (ou i é maior que N). Foi importada como está; corrija se necessário.',
            self::InstallmentWithoutGroup => 'Parcelas soltas: o legado não guardou a que compra pertencem e o importador não adivinha. '
                .'O saldo por membro e período não muda; só a consulta "quais parcelas faltam" não as enxerga como um conjunto. '
                .'Se forem da mesma compra, agrupar exigirá edição (Fase 2); por enquanto ficam avulsas.',
            self::GroupIdInvalid => 'O group_id original não era um UUID e foi descartado (NULL).',
            self::ValueNotPositive => 'Valor zero ou negativo. Confira se é estorno/ajuste ou erro de digitação.',
            self::OrphanReference => 'A referência apontava para um registro que não existe no legado e ficou NULL.',
        };
    }
}
