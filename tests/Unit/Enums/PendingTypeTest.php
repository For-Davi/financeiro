<?php

namespace Tests\Unit\Enums;

use App\Domain\Enums\AuditAction;
use App\Domain\Enums\PendingType;
use App\Domain\Proposals\Proposal;
use PHPUnit\Framework\TestCase;

/** Os tipos de proposta (F2-05). Puro: sem banco. */
class PendingTypeTest extends TestCase
{
    public function test_os_valores_gravados_no_banco_nao_mudam(): void
    {
        // Estes textos já estão em linhas de `pending_actions`: renomear um quebra pendências antigas.
        $this->assertSame([
            'create_movements',
            'update_movements',
            'delete_movements',
            'create_receipts',
            'update_receipts',
            'delete_receipts',
            'create_entity',
            'rename_entity',
            'archive_entity',
            'unarchive_entity',
            'undo',
        ], array_map(fn (PendingType $tipo): string => $tipo->value, PendingType::cases()));
    }

    public function test_todo_valor_cabe_na_coluna_type(): void
    {
        foreach (PendingType::cases() as $tipo) {
            $this->assertLessThanOrEqual(50, strlen($tipo->value), $tipo->value);
        }
    }

    public function test_cada_tipo_tem_a_sua_classe_de_proposta(): void
    {
        $classes = [];

        foreach (PendingType::cases() as $tipo) {
            $classe = $tipo->proposalClass();

            $this->assertTrue(class_exists($classe), $tipo->value);
            $this->assertTrue(is_subclass_of($classe, Proposal::class), $tipo->value);
            $classes[$classe] = true;
        }

        $this->assertCount(count(PendingType::cases()), $classes, 'Duas propostas dividem a mesma classe.');
    }

    public function test_acao_de_auditoria_de_cada_tipo(): void
    {
        $esperado = [
            'create_movements' => AuditAction::Create,
            'create_receipts' => AuditAction::Create,
            'create_entity' => AuditAction::Create,
            'update_movements' => AuditAction::Update,
            'update_receipts' => AuditAction::Update,
            'rename_entity' => AuditAction::Update,
            'delete_movements' => AuditAction::Delete,
            'delete_receipts' => AuditAction::Delete,
            'archive_entity' => AuditAction::Archive,
            'unarchive_entity' => AuditAction::Unarchive,
            'undo' => AuditAction::Undo,
        ];

        foreach (PendingType::cases() as $tipo) {
            $this->assertSame($esperado[$tipo->value], $tipo->auditAction(), $tipo->value);
        }

        $this->assertCount(count($esperado), PendingType::cases());
    }

    public function test_acoes_de_auditoria_tem_os_textos_que_o_log_ja_usa(): void
    {
        // O default da AuditLogFactory é 'create'; o /desfazer (F2-09) lê estes textos e grava 'undo'.
        $this->assertSame(
            ['create', 'update', 'delete', 'archive', 'unarchive', 'undo', 'disable', 'enable'],
            array_map(fn (AuditAction $acao): string => $acao->value, AuditAction::cases()),
        );
    }
}
