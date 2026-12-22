<?php

/*
 * This file is part of the "FarbfaecherBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\FarbfaecherBundle\Service;

use KimaiPlugin\FarbfaecherBundle\Color\Oklab;
use KimaiPlugin\FarbfaecherBundle\Model\ColorGraph;
use KimaiPlugin\FarbfaecherBundle\Model\ColorNode;
use KimaiPlugin\FarbfaecherBundle\Model\PlannedChange;
use KimaiPlugin\FarbfaecherBundle\Model\SkippedColor;
use KimaiPlugin\FarbfaecherBundle\Model\SkipReason;
use Symfony\Component\Yaml\Yaml;

/**
 * The own colors of all entries as a YAML file, to carry them to another Kimai. Entries are matched by
 * their names, ids differ between instances:
 *
 *   format: 1
 *   colors:
 *     - { type: project, path: [Customer, Project], color: '#3a7bd5' }
 */
final class ColorScheme
{
    private const FORMAT = 1;
    private const MAX_BYTES = 512 * 1024;
    /** levels written as blocks, the path below stays on one line */
    private const BLOCK_DEPTH = 3;
    private const INDENT = 2;
    /** names per path; an activity is global (1) or belongs to a project (3) */
    private const PATH_LENGTHS = [
        ColorNode::CUSTOMER => [1],
        ColorNode::PROJECT => [2],
        ColorNode::ACTIVITY => [1, 3],
    ];
    /**
     * Lines that open deeply nested blocks ("- - - - a", indented by 9+ spaces): the YAML parser would run
     * out of memory on them, and a color scheme has none.
     */
    private const DEEP_NESTING = '/^(?!---[ \t]*$)(?: {9}|[ \t]*-[ \t]+[-&*!?]|[ \t]*[&!?])/m';

    public function export(ColorGraph $graph): string
    {
        $colors = [];
        foreach (ColorNode::TYPES as $type) {
            $entries = [];
            foreach ($graph->byType($type, true) as $node) {
                if ($node->ownColor !== null) {
                    $entries[] = ['type' => $type, 'path' => $this->namePath($graph, $node), 'color' => $node->ownColor];
                }
            }
            usort($entries, static fn (array $a, array $b) => $a['path'] <=> $b['path']);
            array_push($colors, ...$entries);
        }

        return Yaml::dump(['format' => self::FORMAT, 'colors' => $colors], self::BLOCK_DEPTH, self::INDENT);
    }

    /**
     * What importing the file would change here. Writes nothing.
     *
     * @return array{changes: list<PlannedChange>, skipped: list<SkippedColor>}
     * @throws SchemeException the file is invalid as a whole
     */
    public function read(string $yaml, ColorGraph $graph): array
    {
        $entries = $this->parse($yaml);
        $inFile = array_count_values(array_map(fn (array $e) => $this->identify($e['type'], $e['path']), $entries));

        $here = [];
        foreach ($graph->all() as $node) {
            $here[$this->identify($node->type, $this->namePath($graph, $node))][] = $node;
        }

        $changes = [];
        $skipped = [];
        foreach ($entries as ['type' => $type, 'path' => $path, 'color' => $color]) {
            $id = $this->identify($type, $path);
            $nodes = $here[$id] ?? [];
            $reason = $this->reasonToSkip($nodes, $inFile[$id], $color);
            if ($reason !== null) {
                // a path the file repeats is reported once
                $skipped[$id] = new SkippedColor($type, implode(' › ', $path), $color, $reason);
                continue;
            }
            if ($nodes[0]->ownColor === $color) {
                continue;
            }

            $key = $nodes[0]->getKey();
            $changes[] = new PlannedChange(
                $nodes[0],
                $graph->path($key),
                $graph->effectiveColor($key),
                $graph->colorSource($key),
                $color,
                PlannedChange::REASON_IMPORT,
            );
        }

        return ['changes' => $changes, 'skipped' => array_values($skipped)];
    }

    /**
     * @param list<ColorNode> $nodes entries here with the path of the file entry
     */
    private function reasonToSkip(array $nodes, int $timesInFile, string $color): ?SkipReason
    {
        if (\count($nodes) === 0) {
            return SkipReason::Missing;
        }
        if ($timesInFile > 1) {
            return SkipReason::Duplicate;
        }
        if (\count($nodes) > 1) {
            return SkipReason::Ambiguous;
        }
        if ($color === GraphBuilder::NO_COLOR) {
            return SkipReason::NoColor;
        }
        // nothing to say about a locked entry that has the color already
        if ($nodes[0]->locked && $nodes[0]->ownColor !== $color) {
            return SkipReason::Locked;
        }

        return null;
    }

    /**
     * @return list<array{type: string, path: list<string>, color: string}>
     * @throws SchemeException
     */
    private function parse(string $yaml): array
    {
        if (\strlen($yaml) > self::MAX_BYTES) {
            throw new SchemeException('farbfaecher.import.error.size');
        }
        // the line breaks and the byte order mark as the parser sees them
        $yaml = str_replace(["\r\n", "\r"], "\n", preg_replace('/^\xEF\xBB\xBF/', '', $yaml) ?? '');
        if (preg_match(self::DEEP_NESTING, $yaml) !== 0) {
            throw new SchemeException('farbfaecher.import.error.yaml');
        }

        try {
            // no flags: no objects, constants or custom tags from a foreign file
            $data = Yaml::parse($yaml);
        } catch (\Throwable) {
            throw new SchemeException('farbfaecher.import.error.yaml');
        }

        if (!\is_array($data) || !\array_key_exists('format', $data)) {
            throw new SchemeException('farbfaecher.import.error.structure');
        }
        if ($data['format'] !== self::FORMAT) {
            throw new SchemeException('farbfaecher.import.error.format');
        }
        $colors = $data['colors'] ?? null;
        if (!\is_array($colors) || !array_is_list($colors)) {
            throw new SchemeException('farbfaecher.import.error.structure');
        }

        return array_map($this->entry(...), $colors, array_keys($colors));
    }

    /**
     * @return array{type: string, path: list<string>, color: string}
     * @throws SchemeException
     */
    private function entry(mixed $entry, int $index): array
    {
        $number = $index + 1;
        $type = \is_array($entry) ? ($entry['type'] ?? null) : null;
        if (!\in_array($type, ColorNode::TYPES, true)) {
            throw new SchemeException('farbfaecher.import.error.type', $number);
        }

        $path = $entry['path'] ?? null;
        if (!\is_array($path) || !array_is_list($path) || !\in_array(\count($path), self::PATH_LENGTHS[$type], true)) {
            throw new SchemeException('farbfaecher.import.error.path', $number);
        }
        foreach ($path as $name) {
            // "!!binary" can carry bytes that are no text
            if (!\is_string($name) || $name === '' || preg_match('//u', $name) !== 1) {
                throw new SchemeException('farbfaecher.import.error.path', $number);
            }
        }

        $color = $entry['color'] ?? null;
        $color = \is_string($color) ? Oklab::normalizeHex($color) : null;
        if ($color === null) {
            throw new SchemeException('farbfaecher.import.error.color', $number);
        }

        return ['type' => $type, 'path' => $path, 'color' => $color];
    }

    /**
     * @return list<string> names from the customer down to the entry itself
     */
    private function namePath(ColorGraph $graph, ColorNode $node): array
    {
        $names = [$node->name];
        while ($node->parentKey !== null && $graph->has($node->parentKey)) {
            $node = $graph->get($node->parentKey);
            array_unshift($names, $node->name);
        }

        return $names;
    }

    /**
     * @param list<string> $path
     */
    private function identify(string $type, array $path): string
    {
        return json_encode([$type, $path], \JSON_THROW_ON_ERROR);
    }
}
