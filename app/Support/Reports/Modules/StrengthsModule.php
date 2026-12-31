<?php

namespace App\Support\Reports\Modules;

class StrengthsModule extends GroupedBulletListModule
{
    public function key(): string
    {
        return 'strengths';
    }

    public function label(): string
    {
        return 'Strengths';
    }

    public function description(): string
    {
        return 'Bullet-point strengths grouped by System and involved programs.';
    }

    public function icon(): string
    {
        return 'bi-hand-thumbs-up';
    }

    public function itemNoun(): string
    {
        return 'strength';
    }
}
