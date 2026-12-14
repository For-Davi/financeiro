<?php

namespace Tests\Unit\Enums;

use App\Domain\Actions\EntityChange;
use App\Domain\Actions\MovementChange;
use App\Domain\Actions\ReceiptChange;
use App\Domain\Actions\UserChange;
use App\Domain\Enums\AuditSubject;
use App\Domain\Enums\DecisionStatus;
use App\Domain\Enums\EntityKind;
use App\Models\Category;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use App\Models\Receipt;
use App\Models\User;
use PHPUnit\Framework\TestCase;

/** O assunto de uma linha de `audit_logs` e o resultado de uma decisão (F2-05). Puro: sem banco. */
class AuditSubjectTest extends TestCase
{
    public function test_os_textos_gravados_no_log_nao_mudam(): void
    {
        $this->assertSame(
            ['movement', 'receipt', 'member', 'origin', 'category', 'user'],
            array_map(fn (AuditSubject $assunto): string => $assunto->value, AuditSubject::cases()),
        );
    }

    public function test_os_tres_de_entidade_sao_os_valores_de_entity_kind(): void
    {
        foreach (EntityKind::cases() as $tipo) {
            $this->assertSame($tipo->value, AuditSubject::from($tipo->value)->value);
        }
    }

    public function test_o_assunto_vem_do_tipo_da_mudanca(): void
    {
        $this->assertSame(AuditSubject::Movement, AuditSubject::forChange(new MovementChange(1, null, [])));
        $this->assertSame(AuditSubject::Receipt, AuditSubject::forChange(new ReceiptChange(1, null, [])));
        $this->assertSame(AuditSubject::Member, AuditSubject::forChange(new EntityChange(EntityKind::Member, 1, null, [])));
        $this->assertSame(AuditSubject::Origin, AuditSubject::forChange(new EntityChange(EntityKind::Origin, 1, null, [])));
        $this->assertSame(AuditSubject::Category, AuditSubject::forChange(new EntityChange(EntityKind::Category, 1, null, [])));
        $this->assertSame(AuditSubject::User, AuditSubject::forChange(new UserChange(1, null, [])));
    }

    public function test_cada_assunto_aponta_para_o_seu_modelo(): void
    {
        $this->assertSame(Movement::class, AuditSubject::Movement->modelClass());
        $this->assertSame(Receipt::class, AuditSubject::Receipt->modelClass());
        $this->assertSame(Member::class, AuditSubject::Member->modelClass());
        $this->assertSame(Origin::class, AuditSubject::Origin->modelClass());
        $this->assertSame(Category::class, AuditSubject::Category->modelClass());
        $this->assertSame(User::class, AuditSubject::User->modelClass());
    }

    public function test_os_modelos_de_entidade_batem_com_os_de_entity_kind(): void
    {
        foreach (EntityKind::cases() as $tipo) {
            $this->assertSame($tipo->modelClass(), AuditSubject::from($tipo->value)->modelClass());
        }
    }

    public function test_os_estados_de_uma_decisao_nao_mudam(): void
    {
        $this->assertSame(
            ['confirmed', 'cancelled', 'refused', 'already_handled', 'expired', 'forbidden', 'not_found'],
            array_map(fn (DecisionStatus $estado): string => $estado->value, DecisionStatus::cases()),
        );
    }
}
