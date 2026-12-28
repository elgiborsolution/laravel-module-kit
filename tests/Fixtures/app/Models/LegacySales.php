<?php

namespace App\Models;

/** Source model with a non-`id` primary key (package tests: kind: report rejects it). */
class LegacySales extends Sales
{
    protected $primaryKey = 'code';
}
