<?php

namespace App\Ai\Usage;

use Carbon\CarbonImmutable;

/** O uso de um dia (`/custo`): a data (meia-noite no fuso do app) e a soma das chamadas dele. */
final readonly class UsageDay
{
    public function __construct(
        public CarbonImmutable $date,
        public UsageTotals $totals,
    ) {}
}
