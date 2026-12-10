<?php

namespace App\Telegram\Dev;

use App\Domain\Actions\ActionException;
use App\Domain\Actions\MovementPatch;
use App\Domain\Actions\ReceiptPatch;
use App\Domain\Enums\EntityKind;
use App\Domain\Proposals\DeleteMovementsProposal;
use App\Domain\Proposals\DeleteReceiptsProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\UpdateMovementsProposal;
use App\Domain\Proposals\UpdateReceiptsProposal;
use App\Domain\Support\DateParser;
use App\Domain\Support\MoneyParser;
use App\Domain\Support\NameNormalizer;
use App\Domain\Support\ParseException;
use App\Domain\Support\Period;

/**
 * Argumentos de `/editar` e `/apagar` → proposta (F2-08, segunda parte). Como o {@see DevProposalBuilder},
 * faz o papel do agente de IA da Fase 3 com uma sintaxe fixa: o resultado é a mesma proposta que o agente
 * produziria, e segue o mesmo caminho (validação, pendência, preview, ✅/❌).
 *
 * O alvo é sempre uma lista de **IDs** (o `#id` que o `/desfazer` mostra, ou o `id` no banco): é assim que
 * o preview mostra exatamente as linhas atingidas (PROJETO.md, 4.1). "A parcela 4 em diante" fica para o
 * agente, que consulta e resolve em IDs. Sem a palavra `recebimento`, o alvo são lançamentos.
 *
 *   /apagar 12 13 14                      → apaga os lançamentos #12, #13 e #14
 *   /apagar recebimento 7                 → apaga o recebimento #7
 *   /editar 12 valor 120 origem nubank    → muda valor e origem do lançamento #12
 *   /editar 12 13 deslocar +1             → adianta um mês a competência de #12 e #13
 *   /editar recebimento 7 data 2026-12-01 → muda a data do recebimento #7
 *
 * Aqui só se **monta** a proposta; ela não confere se os IDs existem nem se o pedido faz sentido: isso é do
 * `ProposalValidator`, que recusa com mensagem em português antes de criar qualquer pendência.
 */
final class DevChangeProposalBuilder
{
    /** Valores que, em origem, categoria e descrição, querem dizer "tirar". */
    private const CLEAR = ['nenhum', 'nenhuma', 'vazio'];

    /** Os campos que cada tipo de alvo aceita (nomes sem acento e em minúsculas; `periodo` vale como `competencia`). */
    public const MOVEMENT_FIELDS = ['valor', 'data', 'competencia', 'deslocar', 'devedor', 'origem', 'categoria', 'descricao'];

    public const RECEIPT_FIELDS = ['valor', 'data', 'competencia', 'devedor', 'descricao'];

    public function __construct(private readonly DevEntityResolver $entities) {}

    /**
     * `[recebimento] ID [ID ...]`.
     *
     * @param  list<string>  $args
     *
     * @throws DevCommandException
     * @throws ActionException
     */
    public function apagar(array $args): Proposal
    {
        [$receipts, $ids, $rest] = $this->target($args);

        if ($rest !== []) {
            throw new DevCommandException(sprintf(
                'Não entendi "%s". Depois do /apagar só vão os IDs (números), separados por espaço.',
                ParseException::excerpt($rest[0]),
            ));
        }

        return $receipts ? new DeleteReceiptsProposal($ids) : new DeleteMovementsProposal($ids);
    }

    /**
     * `[recebimento] ID [ID ...] CAMPO VALOR [CAMPO VALOR ...]`.
     *
     * @param  list<string>  $args
     *
     * @throws DevCommandException
     * @throws ParseException
     * @throws ActionException
     */
    public function editar(array $args): Proposal
    {
        [$receipts, $ids, $rest] = $this->target($args);

        $fields = $this->fields($receipts, $rest);

        return $receipts
            ? new UpdateReceiptsProposal($ids, $this->receiptPatch($fields))
            : new UpdateMovementsProposal($ids, $this->movementPatch($fields));
    }

    /**
     * Separa o tipo do alvo, os IDs e o que sobra.
     *
     * @param  list<string>  $args
     * @return array{bool, list<int>, list<string>} se são recebimentos, os IDs e o resto dos argumentos
     *
     * @throws DevCommandException
     */
    private function target(array $args): array
    {
        $receipts = false;

        if ($args !== [] && ($isReceipt = $this->kindWord($args[0])) !== null) {
            $receipts = $isReceipt;
            array_shift($args);
        }

        $ids = [];

        while ($args !== [] && preg_match('/^#?(\d{1,18})$/', $args[0], $match) === 1) {
            $id = (int) $match[1];

            if ($id < 1) {
                throw new DevCommandException('O ID tem que ser um número maior que zero.');
            }

            $ids[] = $id;
            array_shift($args);
        }

        if ($ids === []) {
            throw new DevCommandException(sprintf(
                'Faltou o ID: informe o número (#id) de cada %s.',
                $receipts ? 'recebimento' : 'lançamento',
            ));
        }

        return [$receipts, array_values(array_unique($ids)), $args];
    }

    /** `true` para recebimento, `false` para lançamento e `null` se o texto não é nenhuma das palavras. */
    private function kindWord(string $text): ?bool
    {
        return match (NameNormalizer::normalize($text)) {
            'recebimento', 'recebimentos' => true,
            'lancamento', 'lancamentos' => false,
            default => null,
        };
    }

    /**
     * Pares `campo valor`, na ordem em que vieram, com o nome do campo já normalizado.
     *
     * @param  list<string>  $rest
     * @return array<string, string> campo → texto do valor
     *
     * @throws DevCommandException
     */
    private function fields(bool $receipts, array $rest): array
    {
        if ($rest === []) {
            throw new DevCommandException('Diga o que mudar: um campo e o novo valor (ex.: valor 120).');
        }

        $allowed = $receipts ? self::RECEIPT_FIELDS : self::MOVEMENT_FIELDS;
        $fields = [];

        for ($i = 0; $i < count($rest); $i += 2) {
            $name = $this->fieldName($rest[$i]);

            if (! in_array($name, $allowed, true)) {
                throw new DevCommandException(sprintf(
                    'Não sei editar "%s" em %s. Campos: %s.',
                    ParseException::excerpt($rest[$i]),
                    $receipts ? 'recebimento' : 'lançamento',
                    implode(', ', $allowed),
                ));
            }

            if (array_key_exists($name, $fields)) {
                throw new DevCommandException(sprintf('O campo "%s" apareceu duas vezes.', $name));
            }

            if (! array_key_exists($i + 1, $rest)) {
                throw new DevCommandException(sprintf('Faltou o novo valor depois de "%s".', $name));
            }

            $fields[$name] = $rest[$i + 1];
        }

        return $fields;
    }

    private function fieldName(string $text): string
    {
        $name = NameNormalizer::normalize($text);

        return $name === 'periodo' ? 'competencia' : $name;
    }

    /**
     * @param  array<string, string>  $fields
     *
     * @throws DevCommandException
     * @throws ParseException
     * @throws ActionException
     */
    private function movementPatch(array $fields): MovementPatch
    {
        $patch = MovementPatch::none();

        foreach ($fields as $field => $text) {
            $patch = match ($field) {
                'valor' => $patch->value(MoneyParser::parse($text)),
                'data' => $patch->dateBuy(DateParser::parse($text)),
                'competencia' => $patch->period(Period::parse($text)),
                'deslocar' => $patch->shiftPeriod($this->months($text)),
                'devedor' => $patch->member($this->entities->id(EntityKind::Member, $text)),
                'origem' => $patch->origin($this->optionalEntity(EntityKind::Origin, $text)),
                'categoria' => $patch->category($this->optionalEntity(EntityKind::Category, $text)),
                default => $patch->description($this->clears($text) ? null : $text),
            };
        }

        return $patch;
    }

    /**
     * @param  array<string, string>  $fields
     *
     * @throws DevCommandException
     * @throws ParseException
     */
    private function receiptPatch(array $fields): ReceiptPatch
    {
        $patch = ReceiptPatch::none();

        foreach ($fields as $field => $text) {
            $patch = match ($field) {
                'valor' => $patch->value(MoneyParser::parse($text)),
                'data' => $patch->dateReceipt(DateParser::parse($text)),
                'competencia' => $patch->period(Period::parse($text)),
                'devedor' => $patch->member($this->entities->id(EntityKind::Member, $text)),
                default => $patch->description($this->clears($text) ? null : $text),
            };
        }

        return $patch;
    }

    /** Origem ou categoria: um nome que resolve, ou `-`/`nenhuma` para tirar do lançamento. */
    private function optionalEntity(EntityKind $kind, string $text): ?int
    {
        return $this->clears($text) ? null : $this->entities->id($kind, $text);
    }

    private function clears(string $text): bool
    {
        $text = trim($text);

        return $text === '-' || in_array(NameNormalizer::normalize($text), self::CLEAR, true);
    }

    /** `+1`, `-2` ou `3`: quantos meses adiantar (positivo) ou antecipar (negativo). */
    private function months(string $text): int
    {
        if (preg_match('/^([+-]?)(\d{1,3})$/', trim($text), $match) !== 1) {
            throw new DevCommandException(sprintf(
                'Não entendi "%s" como número de meses. Use por exemplo +1 ou -2.',
                ParseException::excerpt($text),
            ));
        }

        $months = (int) $match[2];

        return $match[1] === '-' ? -$months : $months;
    }
}
