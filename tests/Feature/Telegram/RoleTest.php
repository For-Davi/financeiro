<?php

namespace Tests\Feature\Telegram;

use App\Domain\Enums\Role;
use Tests\TestCase;

class RoleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // IDs fictícios: os testes nunca dependem dos IDs reais do .env.
        config([
            'financeiro.telegram.admin_ids' => [111],
            'financeiro.telegram.allowed_ids' => [222, 111],
        ]);
    }

    public function test_id_de_admin_resolve_para_admin(): void
    {
        $this->assertSame(Role::Admin, Role::forTelegramId(111));
    }

    public function test_admin_que_tambem_esta_na_allowlist_continua_admin(): void
    {
        // 111 está nas duas listas; o papel mais forte vence.
        $this->assertSame(Role::Admin, Role::forTelegramId(111));
    }

    public function test_id_so_da_allowlist_resolve_para_viewer(): void
    {
        $this->assertSame(Role::Viewer, Role::forTelegramId(222));
    }

    public function test_admin_fora_da_allowlist_e_permitido(): void
    {
        config(['financeiro.telegram.allowed_ids' => []]);

        $this->assertSame(Role::Admin, Role::forTelegramId(111));
    }

    public function test_id_desconhecido_nao_tem_papel(): void
    {
        $this->assertNull(Role::forTelegramId(333));
    }

    public function test_id_nulo_nao_tem_papel(): void
    {
        $this->assertNull(Role::forTelegramId(null));
    }

    public function test_so_admin_escreve(): void
    {
        $this->assertTrue(Role::Admin->canWrite());
        $this->assertFalse(Role::Viewer->canWrite());
    }
}
