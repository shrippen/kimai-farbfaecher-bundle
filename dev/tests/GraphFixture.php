<?php

/*
 * This file is part of the "FarbfaecherBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\FarbfaecherBundle\Tests;

use App\Configuration\ConfigLoaderInterface;
use App\Configuration\SystemConfiguration;
use KimaiPlugin\FarbfaecherBundle\Configuration\FarbfaecherConfiguration;
use KimaiPlugin\FarbfaecherBundle\Model\ColorGraph;
use KimaiPlugin\FarbfaecherBundle\Model\ColorNode;
use KimaiPlugin\FarbfaecherBundle\Service\ColorEngine;

/**
 * Small graphs and settings without a database.
 */
trait GraphFixture
{
    // no constant: a trait may have one only since PHP 8.2
    private static string $generated = '#bada55';

    private function graph(ColorNode ...$nodes): ColorGraph
    {
        $graph = new ColorGraph(90);
        foreach ($nodes as $node) {
            $graph->add($node);
        }

        return $graph;
    }

    private function customer(int $id, ?string $color, bool $visible = true, bool $locked = false, float $hours = 0.0): ColorNode
    {
        return new ColorNode(ColorNode::CUSTOMER, $id, 'Customer ' . $id, $color, self::$generated, null, $visible, $locked, $hours);
    }

    private function project(int $id, int $customer, ?string $color): ColorNode
    {
        return new ColorNode(ColorNode::PROJECT, $id, 'Project ' . $id, $color, self::$generated, 'customer:' . $customer, true, false);
    }

    private function activity(int $id, ?int $project, ?string $color): ColorNode
    {
        $parent = $project === null ? null : 'project:' . $project;

        return new ColorNode(ColorNode::ACTIVITY, $id, 'Activity ' . $id, $color, self::$generated, $parent, true, false);
    }

    /**
     * @param array<string, mixed> $settings on top of the defaults, e.g. ['farbfaecher.color_blind' => true]
     */
    private function engine(array $settings = []): ColorEngine
    {
        return new ColorEngine($this->configuration($settings));
    }

    /**
     * @param array<string, mixed> $settings see engine()
     */
    private function configuration(array $settings = []): FarbfaecherConfiguration
    {
        $loader = $this->createStub(ConfigLoaderInterface::class);
        $loader->method('getConfigurations')->willReturn([]);
        $settings += ['farbfaecher.palette' => FarbfaecherConfiguration::PALETTE_FREE];

        return new FarbfaecherConfiguration(new SystemConfiguration($loader, $settings));
    }
}
