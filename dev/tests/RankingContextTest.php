<?php

/*
 * This file is part of the "FarbfaecherBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\FarbfaecherBundle\Tests;

use KimaiPlugin\FarbfaecherBundle\Color\Candidate;
use KimaiPlugin\FarbfaecherBundle\Color\Oklab;
use KimaiPlugin\FarbfaecherBundle\Color\RankingContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RankingContextTest extends TestCase
{
    use GraphFixture;

    private const LIMIT = 24.0;

    /**
     * The ranking splits the weight into a base part and the rest; together they have to be the
     * weight of the graph, also with hidden entries: penalty = Σ weight · f(ΔE).
     */
    #[DataProvider('visibility')]
    public function testPenaltyUsesTheGraphsWeight(bool $visible): void
    {
        $graph = $this->graph(
            $node = $this->customer(1, null, visible: $visible),
            $shown = $this->customer(2, '#2040ff'),
            $hidden = $this->customer(3, '#4020ff', visible: false),
        );
        $context = new RankingContext($graph, self::LIMIT, fn (string $hex) => [Oklab::fromHex($hex) ?? []]);
        $context->place($shown, '#2040ff');
        $context->place($hidden, '#4020ff');
        $lab = Oklab::fromHex('#0000ff') ?? [];

        $penalty = $context->rank($node, [new Candidate('#0000ff', $lab)])[0]['penalty'];

        $expected = $graph->weight($node, $shown) * $this->falloff($lab, '#2040ff')
            + $graph->weight($node, $hidden) * $this->falloff($lab, '#4020ff');
        self::assertGreaterThan(0.0, $expected);
        self::assertEqualsWithDelta($expected, $penalty, 1e-6);
    }

    /**
     * @return iterable<string, array{0: bool}>
     */
    public static function visibility(): iterable
    {
        yield 'visible' => [true];
        yield 'hidden' => [false];
    }

    /**
     * f(ΔE) as in the class comment of RankingContext, without the SAME_PENALTY.
     *
     * @param array{0: float, 1: float, 2: float} $lab
     */
    private function falloff(array $lab, string $other): float
    {
        $d = Oklab::distance($lab, Oklab::fromHex($other) ?? []);
        self::assertGreaterThan(3.0, $d);

        return max(0.0, self::LIMIT - $d) ** 2 + 10.0 * max(0.0, self::LIMIT / 2 - $d) ** 2;
    }
}
