<?php

namespace App\Http\Requests\Entities;

use App\Domain\Actions\EntityNameGuard;
use App\Domain\Actions\NewEntity;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Criar ou editar um cadastro (F6-06): o formulário manda sempre o cadastro inteiro, por isso os campos opcionais
 * são `present` (um pedido sem o campo não pode apagar o que estava gravado). Quem pode chamar é decidido na ROTA
 * (`role:admin`). Aqui só o formato; nome repetido, titular arquivado e afins são das ações de domínio.
 */
abstract class EntityRequest extends FormRequest
{
    /** O estado que a pessoa pediu, já validado. */
    abstract public function toEntity(): NewEntity;

    /** @return array<string, list<mixed>> */
    protected function nameRules(): array
    {
        return ['name' => ['required', 'string', 'max:'.EntityNameGuard::MAX_LENGTH]];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'name' => 'nome',
            'aliases' => 'apelidos',
            'aliases.*' => 'apelido',
            'kind' => 'tipo',
            'payday' => 'dia de vencimento',
            'member_id' => 'titular',
        ];
    }
}
