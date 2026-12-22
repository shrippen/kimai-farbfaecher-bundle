<?php

/*
 * This file is part of the "FarbfaecherBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\FarbfaecherBundle\Tests;

use KimaiPlugin\FarbfaecherBundle\Color\Oklab;
use KimaiPlugin\FarbfaecherBundle\Service\ColorMap;
use PHPUnit\Framework\TestCase;

final class ColorMapTest extends TestCase
{
    use GraphFixture;

    /**
     * The map and the judging draw the same line: what is gray there has no hue here.
     */
    public function testGrayOfTheEngineIsGrayOnTheMap(): void
    {
        // chroma 0.032: between the two limits the map and the engine once had
        $chroma = Oklab::toLch(Oklab::fromHex('#928070') ?? [])[1];
        self::assertGreaterThan(0.03, $chroma);
        self::assertLessThan(0.04, $chroma);
        $graph = $this->graph($this->customer(1, '#928070'), $this->customer(2, '#0000ff'));

        $points = (new ColorMap($this->configuration()))->points($graph)['customer'];

        self::assertSame(2.0, $points[0]['x']);
        self::assertGreaterThan(4.0, $points[1]['x']);
    }
}
