<?php

namespace Tests\Unit\Actions;

use App\Domain\Actions\NewEntity;
use App\Domain\Enums\EntityKind;
use App\Domain\Enums\OriginKind;
use PHPUnit\Framework\TestCase;

/** Uma entidade a criar (F2-03): só carrega e limpa os dados. Puro: sem banco. */
class NewEntityTest extends TestCase
{
    public function test_devedor(): void
    {
        $nova = NewEntity::member('Beatriz', ['Bia']);

        $this->assertSame(EntityKind::Member, $nova->kind);
        $this->assertSame('Beatriz', $nova->name);
        $this->assertSame(['Bia'], $nova->aliases);
    }

    public function test_origem_sem_nada_alem_do_nome_e_do_tipo_outro(): void
    {
        $nova = NewEntity::origin('Nubank');

        $this->assertSame(EntityKind::Origin, $nova->kind);
        $this->assertSame(OriginKind::Other, $nova->originKind);
        $this->assertNull($nova->payday);
        $this->assertNull($nova->memberId);
        $this->assertSame([], $nova->aliases);
    }

    public function test_origem_completa(): void
    {
        $nova = NewEntity::origin('Nubank', OriginKind::Card, payday: 10, memberId: 3);

        $this->assertSame(OriginKind::Card, $nova->originKind);
        $this->assertSame(10, $nova->payday);
        $this->assertSame(3, $nova->memberId);
    }

    public function test_categoria(): void
    {
        $nova = NewEntity::category('Mercado');

        $this->assertSame(EntityKind::Category, $nova->kind);
        $this->assertSame('Mercado', $nova->name);
        $this->assertSame([], $nova->aliases);
    }

    public function test_nome_e_limpo_espacos_das_pontas_e_repetidos_inclusive_o_nao_separavel(): void
    {
        $this->assertSame('Beatriz Souza', NewEntity::member("  Beatriz \u{00A0}  Souza\n")->name);
        $this->assertSame('Mercado Livre', NewEntity::category("\tMercado   Livre ")->name);
        $this->assertSame('Itaú', NewEntity::origin('  Itaú ')->name, 'o acento é preservado');
    }

    public function test_apelidos_sao_limpos_e_os_em_branco_somem(): void
    {
        $nova = NewEntity::member('Beatriz', ['  Bia ', '', '   ', "\u{00A0}", 'Bê  Souza']);

        $this->assertSame(['Bia', 'Bê Souza'], $nova->aliases);
    }

    public function test_apelido_repetido_some_ignorando_caixa_e_acento(): void
    {
        $nova = NewEntity::member('Beatriz', ['Bia', 'BIA', 'bía', 'Bi']);

        $this->assertSame(['Bia', 'Bi'], $nova->aliases);
    }

    public function test_apelido_repetido_some_ignorando_pontuacao_e_apostrofo(): void
    {
        $nova = NewEntity::member('Beatriz', ["D'Ávila", 'd’avila', 'D-Ávila']);

        // "d'ávila" e "d’avila" são o mesmo apelido ("davila"); "d-ávila" tem separador ("d avila").
        $this->assertSame(["D'Ávila", 'D-Ávila'], $nova->aliases);
    }

    public function test_apelido_igual_ao_nome_some_por_ser_redundante(): void
    {
        $nova = NewEntity::member('José', ['jose', 'Zé']);

        $this->assertSame(['Zé'], $nova->aliases);
    }

    public function test_apelido_sem_letras_nem_numeros_segue_adiante_para_a_acao_recusar(): void
    {
        $nova = NewEntity::member('Beatriz', ['!!', '??']);

        $this->assertSame(['!!', '??'], $nova->aliases);
    }

    public function test_so_devedor_tem_apelidos(): void
    {
        $this->assertSame([], NewEntity::origin('Nubank')->aliases);
        $this->assertSame([], NewEntity::category('Mercado')->aliases);
    }
}
