<?php

/*
|--------------------------------------------------------------------------
| Tela de usuários (F6-04)
|--------------------------------------------------------------------------
|
| Avisos da tela de usuários do painel. Feitos à mão (não existem no framework).
|
*/

return [
    'created' => 'Usuário criado.',
    'updated' => 'Alterações salvas.',
    'disabled' => 'Conta desativada. A pessoa foi desconectada.',
    'enabled' => 'Conta reativada.',

    // Regras que protegem o acesso ao painel (veja `App\Actions\Users`).
    'cannot_disable_self' => 'Você não pode desativar a sua própria conta. Peça a outro administrador.',
    'cannot_demote_self' => 'Você não pode tirar o seu próprio papel de administrador. Peça a outro administrador.',
    'last_admin' => 'Esta é a última conta de administrador ativa. Crie ou reative outro administrador antes.',
];
