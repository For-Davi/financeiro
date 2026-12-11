<?php

/*
|--------------------------------------------------------------------------
| laravel/ai — configuração do Financeiro
|--------------------------------------------------------------------------
|
| O pacote traz 19 provedores e recursos de imagem, áudio, embeddings etc. O Financeiro usa só texto, com a
| Anthropic (PROJETO.md, seção 8), então este arquivo guarda só isso. Para outro provedor ou recurso, copie
| o bloco de `vendor/laravel/ai/config/ai.php`.
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | Provedor padrão
    |--------------------------------------------------------------------------
    */

    'default' => 'anthropic',

    /*
    |--------------------------------------------------------------------------
    | Conversas
    |--------------------------------------------------------------------------
    |
    | `generate_title` vem ligado no pacote e faz UMA CHAMADA EXTRA à IA por conversa nova só para dar
    | título a ela. O Financeiro não usa título e cada chamada custa tokens que o `llm_usage` não veria:
    | fica desligado (o título vira o começo da frase do usuário, sem custo). Travado por teste em
    | `tests/Feature/Ai/AnthropicSdkContractTest.php`.
    |
    */

    'conversations' => [
        'generate_title' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Provedores
    |--------------------------------------------------------------------------
    */

    'providers' => [
        'anthropic' => [
            'driver' => 'anthropic',
            'key' => env('ANTHROPIC_API_KEY'),
            'url' => env('ANTHROPIC_URL', 'https://api.anthropic.com/v1'),
            // Modelo do agente (PROJETO.md, 8.1): Haiku 5.5; Sonnet 5.5 só onde o Haiku falhar (F3-09).
            'models' => [
                'text' => [
                    'default' => env('FINANCEIRO_AI_MODEL', 'claude-haiku-5-5'),
                ],
            ],
        ],
    ],

];
