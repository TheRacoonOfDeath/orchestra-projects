<?php

declare(strict_types=1);

namespace Orchestra\Projects\Fee;

/**
 * Which of the two amounts of a project fee a participant owes.
 */
enum FeeVariant: string
{
    case Normal = 'normal';
    case Discounted = 'discounted';

    public function label(): string
    {
        return match ($this) {
            self::Normal => \__('normal', 'orchestra-projects'),
            self::Discounted => \__('discounted', 'orchestra-projects'),
        };
    }
}
