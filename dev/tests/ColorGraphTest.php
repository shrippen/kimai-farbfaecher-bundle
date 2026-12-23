<?php

/*
 * This file is part of the "FarbfaecherBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\FarbfaecherBundle\Tests;

use PHPUnit\Framework\TestCase;

final class ColorGraphTest extends TestCase
{
    use GraphFixture;

    /**
     * base 0.3, + 0.7 for siblings, + 1.5 · log2(1 + weeks booked together)
     */
    public function testWeight(): void
    {
        $graph = $this->graph(
            $this->customer(1, null),
            $this->customer(2, null),
            $one = $this->project(1, 1, null),
            $sibling = $this->project(2, 1, null),
            $stranger = $this->project(3, 2, null),
        );
        self::assertEqualsWithDelta(1.0, $graph->weight($one, $sibling), 1e-9);
        self::assertEqualsWithDelta(0.3, $graph->weight($one, $stranger), 1e-9);

        for ($week = 0; $week < 3; $week++) {
            $graph->addCooccurrence('project:1', 'project:3');
        }

        self::assertEqualsWithDelta(0.3 + 1.5 * 2, $graph->weight($one, $stranger), 1e-9);
        self::assertSame(3, $graph->getCooccurrence('project:3', 'project:1'));
    }

    public function testHiddenCountsATenth(): void
    {
        $graph = $this->graph($a = $this->customer(1, null), $hidden = $this->customer(2, null, visible: false));

        self::assertEqualsWithDelta(0.1, $graph->weight($a, $hidden), 1e-9);
        self::assertEqualsWithDelta(0.03, $graph->baseWeight($a, $hidden), 1e-9);
    }

    public function testDifferentTypesNeverClash(): void
    {
        $graph = $this->graph($customer = $this->customer(1, null), $project = $this->project(1, 1, null));

        self::assertSame(0.0, $graph->weight($customer, $project));
        self::assertSame(0.0, $graph->weight($customer, $customer));
    }

    public function testColorFallback(): void
    {
        $graph = $this->graph(
            $this->customer(1, '#ff0000'),
            $this->project(1, 1, null),
            $this->activity(1, 1, '#00ff00'),
            $this->activity(2, 1, null),
            $this->activity(3, null, null),
        );

        self::assertSame(['#00ff00', 'own'], [$graph->effectiveColor('activity:1'), $graph->colorSource('activity:1')]);
        self::assertSame(['#ff0000', 'inherited'], [$graph->effectiveColor('activity:2'), $graph->colorSource('activity:2')]);
        self::assertSame([self::$generated, 'generated'], [$graph->effectiveColor('activity:3'), $graph->colorSource('activity:3')]);
        self::assertSame('#0000ff', $graph->effectiveColor('activity:2', ['project:1' => '#0000ff']));
    }
}
