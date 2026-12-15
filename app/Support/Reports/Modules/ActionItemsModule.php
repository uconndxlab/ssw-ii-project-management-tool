<?php

namespace App\Support\Reports\Modules;

class ActionItemsModule extends GroupedBulletListModule
{
    public function key(): string
    {
        return 'action_items';
    }

    public function label(): string
    {
        return 'Action Items';
    }

    public function description(): string
    {
        return 'Bullet-point action items grouped by System and involved programs.';
    }

    public function icon(): string
    {
        return 'bi-list-check';
    }

    public function itemNoun(): string
    {
        return 'action item';
    }
}
