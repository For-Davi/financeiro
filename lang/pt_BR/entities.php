<?php

/*
|--------------------------------------------------------------------------
| Telas de cadastro (F6-06)
|--------------------------------------------------------------------------
|
| Avisos das telas de devedores, origens e categorias. Feitos à mão (não existem no framework). As recusas das
| regras ("já existe…") vêm prontas das ações de domínio, em `app/Domain/Actions`.
|
*/

return [
    'member' => [
        'created' => 'Devedor cadastrado.',
        'updated' => 'Alterações salvas.',
        'archived' => 'Devedor arquivado.',
        'unarchived' => 'Devedor desarquivado.',
    ],
    'origin' => [
        'created' => 'Origem cadastrada.',
        'updated' => 'Alterações salvas.',
        'archived' => 'Origem arquivada.',
        'unarchived' => 'Origem desarquivada.',
    ],
    'category' => [
        'created' => 'Categoria cadastrada.',
        'updated' => 'Alterações salvas.',
        'archived' => 'Categoria arquivada.',
        'unarchived' => 'Categoria desarquivada.',
    ],
];
