<?php

/*
 * This file is part of the "FarbfaecherBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\FarbfaecherBundle\Service;

use KimaiPlugin\FarbfaecherBundle\Color\Oklab;
use KimaiPlugin\FarbfaecherBundle\Configuration\FarbfaecherConfiguration;
use KimaiPlugin\FarbfaecherBundle\Model\ColorGraph;
use KimaiPlugin\FarbfaecherBundle\Model\ColorNode;

/**
 * The color map of the overview: where every color sits.
 */
final class ColorMap
{
    public function __construct(private readonly FarbfaecherConfiguration $configuration)
    {
    }

    /**
     * Position of every color on a hue (x) / lightness (y) plane in percent, per type.
     *
     * @return array<string, list<array{hex: string, name: string, x: float, y: float, own: bool}>>
     */
    public function points(ColorGraph $graph): array
    {
        $result = [];
        foreach (ColorNode::TYPES as $type) {
            $points = [];
            foreach ($graph->byType($type, $this->configuration->isIncludeHidden()) as $key => $node) {
                [$l, $c, $h] = Oklab::toLch($graph->effectiveLab($key));
                $points[] = [
                    'hex' => $graph->effectiveColor($key),
                    'name' => $graph->path($key),
                    // grays have no meaningful hue: left edge (2 %, fully visible); colors: 4 … 100 %
                    'x' => $c < Oklab::GRAY_CHROMA ? 2.0 : round(4 + $h / 360 * 96, 2),
                    // lightness 1 … 0 → 5 … 95 %, so marks at the edges stay visible
                    'y' => round(5 + (1 - $l) * 90, 2),
                    'own' => $graph->colorSource($key) === 'own',
                ];
            }
            $result[$type] = $points;
        }

        return $result;
    }
}
