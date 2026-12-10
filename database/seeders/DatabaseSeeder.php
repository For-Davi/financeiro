<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     *
     * Sem usuários web: o acesso é por telegram_users. De propósito não semeia nada:
     * o banco `financeiro` recebe os dados reais do legado (F1-06). Os dados fictícios de
     * demonstração ficam à parte e só rodam se pedidos:
     * `php artisan db:seed --class=DemoSeeder` (ver a trava em DemoSeeder).
     */
    public function run(): void
    {
        //
    }
}
