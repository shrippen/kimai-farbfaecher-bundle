<?php

/*
 * This file is part of the "FarbfaecherBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\FarbfaecherBundle\Tests;

use KimaiPlugin\FarbfaecherBundle\Color\Oklab;
use KimaiPlugin\FarbfaecherBundle\Configuration\FarbfaecherConfiguration as Config;
use KimaiPlugin\FarbfaecherBundle\Model\ColorGraph;
use KimaiPlugin\FarbfaecherBundle\Model\PlannedChange;
use KimaiPlugin\FarbfaecherBundle\Service\ColorPlanner;
use PHPUnit\Framework\TestCase;

final class ColorPlannerTest extends TestCase
{
    use GraphFixture;

    public function testMovesTheLessUsedSide(): void
    {
        $graph = $this->graph($this->customer(1, '#0000ff', hours: 5.0), $this->customer(2, '#0000ff', hours: 50.0));

        $plan = $this->plan($graph, ColorPlanner::SCOPE_CLASHES);

        self::assertCount(1, $plan['before']);
        self::assertSame([], $plan['after']);
        self::assertSame(['customer:1' => PlannedChange::REASON_CLASH], $this->reasons($plan['changes']));
    }

    public function testLockedColorStays(): void
    {
        $graph = $this->graph($this->customer(1, '#0000ff', locked: true), $this->customer(2, '#0000ff', hours: 50.0));

        foreach (ColorPlanner::SCOPES as $scope) {
            self::assertArrayNotHasKey('customer:1', $this->reasons($this->plan($graph, $scope)['changes']));
        }
        self::assertArrayHasKey('customer:2', $this->reasons($this->plan($graph, ColorPlanner::SCOPE_CLASHES)['changes']));
    }

    public function testMissingKeepsOwnColors(): void
    {
        $graph = $this->graph($this->customer(1, '#0000ff'), $this->customer(2, '#0000ff'), $this->customer(3, null));

        $changes = $this->plan($graph, ColorPlanner::SCOPE_MISSING)['changes'];

        self::assertSame(['customer:3' => PlannedChange::REASON_MISSING], $this->reasons($changes));
        self::assertSame('generated', $changes[0]->oldSource);
    }

    public function testNoColorTwice(): void
    {
        $nodes = [];
        for ($id = 1; $id <= 20; $id++) {
            $nodes[] = $this->customer($id, '#0000ff');
        }

        $plan = $this->plan($this->graph(...$nodes), ColorPlanner::SCOPE_ALL);

        $colors = array_map(fn (PlannedChange $c) => $c->newColor, $plan['changes']);
        self::assertCount(20, array_unique($colors));
    }

    /**
     * Related: a project follows its customer into the new color family.
     */
    public function testProjectFollowsCustomer(): void
    {
        $graph = $this->graph(
            $this->customer(1, '#0000ff', hours: 50.0),
            $this->customer(2, '#0000ff'),
            $this->project(1, 2, '#0000ff'),
        );

        $changes = $this->plan($graph, ColorPlanner::SCOPE_CLASHES)['changes'];

        self::assertSame(
            ['customer:2' => PlannedChange::REASON_CLASH, 'project:1' => PlannedChange::REASON_FOLLOW],
            $this->reasons($changes)
        );
        // half of a customer's sector is 40° at most
        self::assertLessThanOrEqual(41.0, Oklab::hueDistance($this->hue($changes[0]->newColor), $this->hue($changes[1]->newColor)));
    }

    /**
     * @return array{changes: list<PlannedChange>, before: list<mixed>, after: list<mixed>}
     */
    private function plan(ColorGraph $graph, string $scope): array
    {
        return (new ColorPlanner($this->engine()))->plan($graph, $scope, Config::STRATEGY_HIERARCHICAL);
    }

    /**
     * @param list<PlannedChange> $changes
     * @return array<string, string> node key => reason
     */
    private function reasons(array $changes): array
    {
        $reasons = [];
        foreach ($changes as $change) {
            $reasons[$change->node->getKey()] = $change->reason;
        }

        return $reasons;
    }

    private function hue(string $hex): float
    {
        return Oklab::toLch(Oklab::fromHex($hex) ?? [0.0, 0.0, 0.0])[2];
    }
}
