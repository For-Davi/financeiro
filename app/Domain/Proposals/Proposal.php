<?php

namespace App\Domain\Proposals;

use App\Domain\Enums\PendingType;

/**
 * O que alguém propôs gravar e ainda não foi gravado (PROJETO.md, 4.1 e 4.2). Cada tipo
 * ({@see PendingType}) é uma classe com os mesmos DTOs que as Actions recebem, já com as entidades
 * resolvidas em IDs, e sabe virar o `payload` JSON de `pending_actions` e voltar.
 *
 * O `payload` é só dado simples (texto, número, `null`, listas): dinheiro como string decimal
 * (`"300.00"`), competência como `"2027-01"`, data como `"2026-12-10"`. Nada de `float`.
 *
 * ⚠️ O preview mostrado ao usuário sai deste objeto, nunca do texto do modelo de IA: o que
 * aparece na tabela é exatamente o que será gravado.
 */
interface Proposal
{
    public function type(): PendingType;

    /**
     * Os dados da proposta, prontos para a coluna `payload`.
     *
     * @return array<string, mixed>
     */
    public function toPayload(): array;

    /**
     * Reconstrói a proposta a partir de um `payload` que {@see self::toPayload()} gerou.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws InvalidProposalPayload campo ausente, com tipo errado ou com valor que não existe
     */
    public static function fromPayload(array $data): self;
}
