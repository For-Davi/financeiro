<?php

/*
|--------------------------------------------------------------------------
| Telas de lançamentos e recebimentos (F6-07)
|--------------------------------------------------------------------------
|
| Avisos de sucesso (com plural: `trans_choice` recebe quantas linhas mudaram). As recusas e os alertas vêm prontos do
| `ProposalValidator` e das ações de domínio, as mesmas mensagens do bot.
|
*/

return [
    'movement' => [
        'created' => '{1} Lançamento gravado.|[2,*] :count parcelas lançadas.',
        'updated' => '{0} Nada mudou.|{1} Lançamento alterado.|[2,*] :count lançamentos alterados.',
        'deleted' => '{1} Lançamento apagado.|[2,*] :count lançamentos apagados.',
    ],
    'receipt' => [
        'created' => 'Recebimento registrado.',
        'updated' => '{0} Nada mudou.|[1,*] Alterações salvas.',
        'deleted' => 'Recebimento apagado.',
    ],
];
