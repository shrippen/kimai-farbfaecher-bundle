<?php

/*
 * This file is part of the "FarbfaecherBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\FarbfaecherBundle\Tests;

use KimaiPlugin\FarbfaecherBundle\Model\ClashLevel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClashLevelTest extends TestCase
{
    use GraphFixture;

    #[DataProvider('levels')]
    public function testEmphasis(ClashLevel $level, int $strength, string $color): void
    {
        self::assertSame([$strength, $color], [$level->strength(), $level->color()]);
    }

    /**
     * @return iterable<string, array{0: ClashLevel, 1: int, 2: string}>
     */
    public static function levels(): iterable
    {
        yield 'critical' => [ClashLevel::Critical, 3, 'red'];
        yield 'warning' => [ClashLevel::Warning, 2, 'orange'];
        yield 'info' => [ClashLevel::Info, 1, 'yellow'];
    }

    public function testCountsEveryLevel(): void
    {
        $graph = $this->graph(
            $this->customer(1, '#ff0000'),
            $this->customer(2, '#00ff00'),
            $this->project(1, 1, '#0000ff'),
            $this->project(2, 2, '#0000ff'),
            $this->project(3, 1, '#0000ff'),
        );

        $count = ClashLevel::count($this->engine()->analyze($graph));

        self::assertSame(['critical' => 1, 'warning' => 2, 'info' => 0], $count);
    }
}
