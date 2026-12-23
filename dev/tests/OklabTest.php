<?php

/*
 * This file is part of the "FarbfaecherBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\FarbfaecherBundle\Tests;

use KimaiPlugin\FarbfaecherBundle\Color\Oklab;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OklabTest extends TestCase
{
    /**
     * Reference values: https://bottosson.github.io/posts/oklab/ and CSS Color 4.
     *
     * @param array{0: float, 1: float, 2: float} $lab
     */
    #[DataProvider('references')]
    public function testMatchesReference(string $hex, array $lab): void
    {
        $actual = Oklab::fromHex($hex);

        self::assertNotNull($actual);
        foreach ($lab as $i => $expected) {
            self::assertEqualsWithDelta($expected, $actual[$i], 0.001);
        }
        self::assertSame($hex, Oklab::toHex($actual));
    }

    /**
     * @return iterable<string, array{0: string, 1: array{0: float, 1: float, 2: float}}>
     */
    public static function references(): iterable
    {
        yield 'white' => ['#ffffff', [1.0, 0.0, 0.0]];
        yield 'black' => ['#000000', [0.0, 0.0, 0.0]];
        yield 'red' => ['#ff0000', [0.6280, 0.2249, 0.1258]];
        yield 'green' => ['#00ff00', [0.8664, -0.2339, 0.1795]];
        yield 'blue' => ['#0000ff', [0.4520, -0.0324, -0.3115]];
    }

    public function testDistance(): void
    {
        $black = Oklab::fromHex('#000000') ?? [];
        $white = Oklab::fromHex('#ffffff') ?? [];

        self::assertEqualsWithDelta(100.0, Oklab::distance($black, $white), 0.01);
        self::assertSame(0.0, Oklab::distance($white, $white));
    }

    /**
     * The variants are compared pairwise, the closest pair counts.
     */
    public function testMinDistanceTakesTheClosestViewer(): void
    {
        $black = Oklab::fromHex('#000000') ?? [];
        $white = Oklab::fromHex('#ffffff') ?? [];

        self::assertEqualsWithDelta(100.0, Oklab::minDistance([$black, $white], [$white, $black]), 0.01);
        self::assertSame(0.0, Oklab::minDistance([$black, $white], [$white, $white]));
    }

    public function testHueWrapsAround(): void
    {
        self::assertEqualsWithDelta(20.0, Oklab::hueDistance(350.0, 10.0), 0.001);
        self::assertEqualsWithDelta(180.0, Oklab::hueDistance(0.0, 180.0), 0.001);
    }

    public function testNormalizesHex(): void
    {
        self::assertSame('#aabbcc', Oklab::normalizeHex(' #ABC '));
        self::assertNull(Oklab::normalizeHex('blue'));
        self::assertNull(Oklab::normalizeHex(null));
    }

    /**
     * Red and green of similar lightness move together for a viewer with red/green blindness.
     */
    public function testSimulationBringsRedGreenCloser(): void
    {
        $red = Oklab::fromHex('#c04040') ?? [];
        $green = Oklab::fromHex('#5a7a20') ?? [];

        $simulated = Oklab::distance(Oklab::simulate($red, 'deutan'), Oklab::simulate($green, 'deutan'));

        self::assertLessThan(Oklab::distance($red, $green) / 2, $simulated);
    }
}
