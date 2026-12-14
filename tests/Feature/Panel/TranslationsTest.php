<?php

namespace Tests\Feature\Panel;

use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * F6-02: o painel fala português. As traduções são nossas (`lang/pt_BR`), feitas à mão a partir das do framework:
 * este teste garante que nenhuma chave do framework ficou sem tradução (ao atualizar o Laravel, uma regra nova
 * de validação sairia em inglês sem ninguém notar) e que nenhuma frase perdeu um marcador (`:min`, `:max`...).
 */
class TranslationsTest extends TestCase
{
    /** @return array<string, array{0: string}> */
    public static function arquivos(): array
    {
        return [
            'auth' => ['auth'],
            'passwords' => ['passwords'],
            'pagination' => ['pagination'],
            'validation' => ['validation'],
        ];
    }

    /** @return array<string, mixed> */
    private function carregar(string $caminho): array
    {
        return Arr::dot(require base_path($caminho));
    }

    #[DataProvider('arquivos')]
    public function test_toda_chave_do_framework_tem_traducao(string $arquivo): void
    {
        $original = $this->carregar("vendor/laravel/framework/src/Illuminate/Translation/lang/en/{$arquivo}.php");
        $traduzido = $this->carregar("lang/pt_BR/{$arquivo}.php");

        $faltam = array_diff(array_keys($original), array_keys($traduzido));

        // `custom` (exemplo) e `attributes` (gancho) não são mensagens.
        $faltam = array_filter($faltam, fn (string $chave) => ! str_starts_with($chave, 'custom') && $chave !== 'attributes');

        $this->assertSame([], array_values($faltam), "Faltam traduzir em lang/pt_BR/{$arquivo}.php.");
    }

    #[DataProvider('arquivos')]
    public function test_a_traducao_mantem_os_marcadores_de_valor_do_original(string $arquivo): void
    {
        $original = $this->carregar("vendor/laravel/framework/src/Illuminate/Translation/lang/en/{$arquivo}.php");
        $traduzido = $this->carregar("lang/pt_BR/{$arquivo}.php");

        $comparadas = 0;

        foreach ($original as $chave => $texto) {
            if (! is_string($texto) || ! isset($traduzido[$chave]) || ! is_string($traduzido[$chave])) {
                continue;
            }

            // `:attribute` pode sumir de uma frase que não o cita ("A senha está incorreta."); os de valor não.
            $this->assertSame(
                $this->marcadores($texto),
                $this->marcadores($traduzido[$chave]),
                "Marcadores diferentes em {$arquivo}.{$chave}.",
            );

            $comparadas++;
        }

        $this->assertGreaterThan(0, $comparadas);
    }

    /** @return list<string> marcadores `:nome` do texto, sem `:attribute`, sem repetição e em ordem alfabética */
    private function marcadores(string $texto): array
    {
        preg_match_all('/:[a-z_]+/', $texto, $achados);

        $lista = array_values(array_diff(array_unique($achados[0]), [':attribute']));
        sort($lista);

        return $lista;
    }

    public function test_as_mensagens_proprias_do_painel_existem(): void
    {
        $this->assertSame('E-mail ou senha incorretos.', trans('auth.failed', [], 'pt_BR'));
        $this->assertStringContainsString(':seconds', trans('auth.throttle', [], 'pt_BR'));
        $this->assertSame('Esta conta foi desativada. Fale com o administrador.', trans('auth.disabled', [], 'pt_BR'));
        $this->assertStringContainsString(':seconds', trans('passwords.limite', [], 'pt_BR'));
    }

    /**
     * F6-04: os avisos da tela de usuários são nossos (`lang/pt_BR/users.php`). As frases que o teste de
     * `UserManagementTest` compara palavra por palavra ficam aqui travadas uma vez, e nenhuma pode ficar sem texto
     * (uma chave que falta apareceria na tela como `users.last_admin`).
     */
    public function test_os_avisos_da_tela_de_usuarios_existem_em_portugues(): void
    {
        $chaves = ['created', 'updated', 'disabled', 'enabled', 'cannot_disable_self', 'cannot_demote_self', 'last_admin'];

        foreach ($chaves as $chave) {
            $texto = trans("users.{$chave}", [], 'pt_BR');

            $this->assertNotSame("users.{$chave}", $texto, "Falta traduzir users.{$chave}.");
            $this->assertNotSame('', trim($texto));
        }

        $this->assertSame($chaves, array_keys(require base_path('lang/pt_BR/users.php')), 'Chave nova em users.php: inclua aqui.');
    }

    /**
     * F6-03: o e-mail de redefinição usa textos do próprio Laravel (traduzidos em `lang/pt_BR.json`, que é como o
     * framework traduz frases soltas). O que impede uma frase de ficar em inglês é o teste do e-mail inteiro,
     * em `PasswordResetTest`; aqui só se confere que o arquivo é JSON válido e que nada foi "traduzido" para si mesmo.
     */
    public function test_o_json_do_e_mail_e_valido_e_traduz_cada_frase(): void
    {
        $json = json_decode(file_get_contents(base_path('lang/pt_BR.json')), true, flags: JSON_THROW_ON_ERROR);

        $this->assertNotEmpty($json);

        foreach ($json as $original => $traduzido) {
            $this->assertNotSame($original, $traduzido, "Sem tradução: {$original}");
            $this->assertSame($this->marcadores($original), $this->marcadores($traduzido), "Marcadores diferentes em: {$original}");
        }
    }
}
