<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Server Side Rendering
    |--------------------------------------------------------------------------
    |
    | O painel não usa renderização no servidor (não há servidor Node para isso,
    | nem aqui nem na VPS).
    |
    */

    'ssr' => [
        'enabled' => false,
        'url' => 'http://127.0.0.1:13714',
    ],

    /*
    |--------------------------------------------------------------------------
    | Pages
    |--------------------------------------------------------------------------
    */

    'pages' => [

        'paths' => [
            resource_path('js/pages'),
        ],

        'extensions' => [
            'tsx',
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Testing
    |--------------------------------------------------------------------------
    |
    | Com `ensure_pages_exist`, o `assertInertia` confere que o arquivo da tela
    | existe: render de página que não existe quebra o teste.
    |
    */

    'testing' => [

        'ensure_pages_exist' => true,

    ],

];
