<?php

/*
 * This file is part of the "FarbfaecherBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\FarbfaecherBundle\Tests;

use KimaiPlugin\FarbfaecherBundle\Color\Oklab;
use KimaiPlugin\FarbfaecherBundle\Configuration\FarbfaecherConfiguration;
use KimaiPlugin\FarbfaecherBundle\Model\ClashLevel;
use PHPUnit\Framework\TestCase;

final class ColorEngineTest extends TestCase
{
    use GraphFixture;

    public function testSameColorOfSiblingsIsCritical(): void
    {
        $graph = $this->graph($this->customer(1, '#0000ff'), $this->customer(2, '#0000ff'), $this->customer(3, '#ffa500'));

        $clashes = $this->engine()->analyze($graph);

        self::assertCount(1, $clashes);
        self::assertSame(ClashLevel::Critical, $clashes[0]->getLevel());
        self::assertSame(0.0, $clashes[0]->distance);
        self::assertSame(['customer:1', 'customer:2'], [$clashes[0]->a->getKey(), $clashes[0]->b->getKey()]);
    }

    public function testWorstClashComesFirst(): void
    {
        $graph = $this->graph(
            $this->customer(1, '#ff0000'),
            $this->customer(2, '#00ff00'),
            $this->project(1, 1, '#0000ff'),
            $this->project(2, 2, '#0000ff'),
            $this->project(3, 1, '#0000ff'),
        );

        $clashes = $this->engine()->analyze($graph);

        self::assertCount(3, $clashes);
        self::assertTrue($clashes[0]->siblings);
        self::assertSame(['critical', 'warning', 'warning'], array_map(fn ($c) => $c->getLevel()->value, $clashes));
    }

    public function testHiddenOnlyOnRequest(): void
    {
        $graph = $this->graph($this->customer(1, '#0000ff'), $this->customer(2, '#0000ff', visible: false));

        self::assertCount(0, $this->engine()->analyze($graph));
        self::assertCount(1, $this->engine(['farbfaecher.include_hidden' => true])->analyze($graph));
    }

    public function testColorBlindClash(): void
    {
        $graph = $this->graph($this->customer(1, '#c04040'), $this->customer(2, '#5a7a20'));

        self::assertCount(0, $this->engine()->analyze($graph));

        $clashes = $this->engine(['farbfaecher.color_blind' => true])->analyze($graph);
        self::assertCount(1, $clashes);
        self::assertTrue($clashes[0]->colorBlindOnly);
    }

    public function testSuggestionsAvoidNeighbors(): void
    {
        $engine = $this->engine(['farbfaecher.strategy' => FarbfaecherConfiguration::STRATEGY_DISTINCT]);
        $graph = $this->graph($this->customer(1, '#0000ff'), $node = $this->customer(2, '#0000ff'));

        $result = $engine->suggest($graph, $node, '#0000ff');

        self::assertCount(6, $result['suggestions']);
        self::assertSame(['Customer 1'], array_column($result['clashes'], 'path'));
        $blue = Oklab::fromHex('#0000ff') ?? [];
        foreach ($result['suggestions'] as $hex) {
            self::assertGreaterThan(12.0, Oklab::distance($blue, Oklab::fromHex($hex) ?? []));
        }
    }
}
