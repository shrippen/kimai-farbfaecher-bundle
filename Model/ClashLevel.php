<?php

/*
 * This file is part of the "FarbfaecherBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\FarbfaecherBundle\Model;

/**
 * How bad a clash is, worst first. Templates and the script of the color field get the levels from here.
 */
enum ClashLevel: string
{
    case Critical = 'critical';
    case Warning = 'warning';
    case Info = 'info';

    /**
     * Emphasis of the kit (kpu-tier): the worse, the higher.
     */
    public function strength(): int
    {
        return match ($this) {
            self::Critical => 3,
            self::Warning => 2,
            self::Info => 1,
        };
    }

    /**
     * Color of the badge, as in Tabler's bg-<color>-lt.
     */
    public function color(): string
    {
        return match ($this) {
            self::Critical => 'red',
            self::Warning => 'orange',
            self::Info => 'yellow',
        };
    }

    /**
     * Translation key.
     */
    public function label(): string
    {
        return 'farbfaecher.level.' . $this->value;
    }

    /**
     * @param list<Clash> $clashes
     * @return array<string, int> level => number of clashes, every level listed, worst first
     */
    public static function count(array $clashes): array
    {
        $count = array_fill_keys(array_column(self::cases(), 'value'), 0);
        foreach ($clashes as $clash) {
            $count[$clash->getLevel()->value]++;
        }

        return $count;
    }
}
