<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /** Único banco em que os testes podem rodar (o RefreshDatabase apaga todas as tabelas dele). */
    private const BANCO_DE_TESTES = 'financeiro_test';

    /**
     * Trava de segurança: roda antes de qualquer trait de teste (inclusive o RefreshDatabase).
     *
     * O <env> do phpunit.xml NÃO sobrescreve uma variável que já exista no ambiente do shell:
     * com DB_DATABASE=financeiro exportado, um teste com RefreshDatabase apagaria o banco real,
     * que guarda os dados importados do legado. Por isso recusamos rodar em qualquer outro banco.
     */
    public function createApplication()
    {
        $app = parent::createApplication();

        $conexao = $app['config']->get('database.default');
        $banco = $app['config']->get("database.connections.{$conexao}.database");

        if ($banco !== self::BANCO_DE_TESTES) {
            throw new RuntimeException(sprintf(
                'Testes só podem rodar no banco "%s", mas a conexão "%s" aponta para "%s". '
                .'Verifique DB_DATABASE no ambiente do shell e no phpunit.xml.',
                self::BANCO_DE_TESTES,
                $conexao,
                $banco,
            ));
        }

        return $app;
    }
}
