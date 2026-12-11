<?php

namespace App\Domain\Queries;

/** O que a tool `aggregate` calcula em cada grupo (seção 8.2). Os valores são os do parâmetro `metric`. */
enum AggregateMetric: string
{
    case Sum = 'sum';
    case Count = 'count';
    case Avg = 'avg';
}
