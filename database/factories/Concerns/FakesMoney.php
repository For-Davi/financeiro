<?php

namespace Database\Factories\Concerns;

trait FakesMoney
{
    /**
     * Valor fictício em reais como string decimal ("123.40"), o mesmo formato que os models
     * devolvem (cast `decimal:2`). O float só existe aqui, dentro do Faker, e nunca é gravado.
     */
    protected function money(float $min = 1, float $max = 500): string
    {
        return number_format(fake()->randomFloat(2, $min, $max), 2, '.', '');
    }
}
