<?php

namespace App\Enums;

enum AboutUsSection: string
{
    case HERO = 'hero';
    case MISSION = 'mission';
    case VISION = 'vision';
    case GOALS = 'goals';
    case TEAM = 'team';

    /**
     * Helper method to extract just the string values for the migration.
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
