<?php

/*
 * This file is part of the "FarbfaecherBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\FarbfaecherBundle\Tests;

use KimaiPlugin\FarbfaecherBundle\Model\ColorNode;
use KimaiPlugin\FarbfaecherBundle\Model\PlannedChange;
use KimaiPlugin\FarbfaecherBundle\Model\SkipReason;
use KimaiPlugin\FarbfaecherBundle\Service\ColorScheme;
use KimaiPlugin\FarbfaecherBundle\Service\SchemeException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ColorSchemeTest extends TestCase
{
    use GraphFixture;

    /**
     * The other instance has other ids, only the names match. Names that look like YAML stay names.
     */
    public function testExportAndReadInAnotherInstance(): void
    {
        $source = $this->graph(
            $this->node(ColorNode::CUSTOMER, 1, '2024', '#ff0000'),
            $this->node(ColorNode::PROJECT, 2, 'a: b # [c] › ü', '#00ff00', 'customer:1'),
            $this->node(ColorNode::ACTIVITY, 3, 'true', '#0000ff', 'project:2'),
            $this->node(ColorNode::ACTIVITY, 4, '2024-01-01', '#111111'),
            $this->node(ColorNode::CUSTOMER, 5, 'No color', null),
        );
        $target = $this->graph(
            $this->node(ColorNode::CUSTOMER, 11, '2024', '#000000'),
            $this->node(ColorNode::PROJECT, 12, 'a: b # [c] › ü', null, 'customer:11'),
            $this->node(ColorNode::ACTIVITY, 13, 'true', '#0000ff', 'project:12'),
            $this->node(ColorNode::ACTIVITY, 14, '2024-01-01', '#222222'),
            $this->node(ColorNode::CUSTOMER, 15, 'No color', '#333333'),
        );
        $scheme = new ColorScheme();

        $result = $scheme->read($scheme->export($source), $target);

        $changes = [];
        foreach ($result['changes'] as $change) {
            self::assertSame(PlannedChange::REASON_IMPORT, $change->reason);
            $changes[$change->node->getKey()] = $change->newColor;
        }
        // same color: no change; without a color in the file: left alone
        self::assertSame(['customer:11' => '#ff0000', 'project:12' => '#00ff00', 'activity:14' => '#111111'], $changes);
        self::assertSame([], $result['skipped']);
        self::assertSame([], $scheme->read($scheme->export($source), $source)['changes']);
    }

    public function testReadNamesWhatItSkips(): void
    {
        $graph = $this->graph(
            $this->node(ColorNode::CUSTOMER, 1, 'Twice', null),
            $this->node(ColorNode::CUSTOMER, 2, 'Twice', null),
            $this->node(ColorNode::CUSTOMER, 3, 'Locked', '#000000', null, true),
            $this->node(ColorNode::CUSTOMER, 4, 'Repeated', null),
            $this->node(ColorNode::CUSTOMER, 5, 'Locked same', '#ff0000', null, true),
        );
        $names = ['Twice', 'Locked', 'Repeated', 'Repeated', 'Nobody', 'Locked same'];
        $yaml = "format: 1\ncolors:\n";
        foreach ($names as $name) {
            $yaml .= "  - { type: customer, path: [" . $name . "], color: '#F00' }\n";
        }

        $result = (new ColorScheme())->read($yaml, $graph);

        self::assertSame([], $result['changes']);
        $skipped = [];
        foreach ($result['skipped'] as $entry) {
            $skipped[] = [$entry->path, $entry->color, $entry->reason];
        }
        self::assertSame([
            ['Twice', '#ff0000', SkipReason::Ambiguous],
            ['Locked', '#ff0000', SkipReason::Locked],
            ['Repeated', '#ff0000', SkipReason::Duplicate],
            ['Nobody', '#ff0000', SkipReason::Missing],
        ], $skipped);
    }

    /**
     * Kimai reads its default gray as "no color": it would delete the color and could not be undone.
     */
    public function testReadSkipsKimaisNoColor(): void
    {
        $graph = $this->graph($this->node(ColorNode::CUSTOMER, 1, 'A', '#ff0000'));
        $yaml = "format: 1\ncolors:\n  - { type: customer, path: [A], color: '#D2D6DE' }\n";

        $result = (new ColorScheme())->read($yaml, $graph);

        self::assertSame([], $result['changes']);
        self::assertSame([SkipReason::NoColor], array_column($result['skipped'], 'reason'));
    }

    /**
     * A file saved by a Windows editor.
     */
    public function testReadTakesByteOrderMarkAndWindowsLines(): void
    {
        $graph = $this->graph($this->node(ColorNode::CUSTOMER, 1, 'A', null));
        $yaml = "\xEF\xBB\xBF---\r\nformat: 1\r\ncolors:\r\n  - type: customer\r\n    path:\r\n      - A\r\n    color: '#abcdef'\r\n";

        self::assertCount(1, (new ColorScheme())->read($yaml, $graph)['changes']);
    }

    #[DataProvider('invalidFiles')]
    public function testInvalidFileIsRejected(string $yaml, string $error, ?int $entry = null): void
    {
        try {
            (new ColorScheme())->read($yaml, $this->graph($this->node(ColorNode::CUSTOMER, 1, 'A', null)));
            self::fail('accepted');
        } catch (SchemeException $ex) {
            self::assertSame(['farbfaecher.import.error.' . $error, $entry], [$ex->getMessage(), $ex->entry]);
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2?: int}>
     */
    public static function invalidFiles(): iterable
    {
        $good = "  - { type: customer, path: [A], color: '#ff0000' }\n";
        // the good first entry must not get through either
        $with = static fn (string $second) => "format: 1\ncolors:\n" . $good . '  - ' . $second . "\n";

        yield 'too large' => [str_repeat('#', 512 * 1024 + 1), 'size'];
        yield 'no YAML' => ["format: 1\ncolors: [", 'yaml'];
        yield 'custom tag' => ["format: !foo 1\ncolors: []", 'yaml'];
        yield 'nested dashes' => [str_repeat('- ', 100000) . 'a', 'yaml'];
        yield 'nested anchors' => [str_repeat('- &a ', 50000) . 'a', 'yaml'];
        yield 'nested indentation' => [implode("\n", array_map(static fn (int $i) => str_repeat(' ', $i) . 'a:', range(0, 900))), 'yaml'];
        yield 'nested brackets' => [str_repeat('[', 100000), 'yaml'];
        yield 'empty' => ['', 'structure'];
        yield 'a word' => ['hello', 'structure'];
        yield 'no format' => ['colors: []', 'structure'];
        yield 'no colors' => ['format: 1', 'structure'];
        yield 'colors is a map' => ["format: 1\ncolors: { a: 1 }", 'structure'];
        yield 'newer format' => ["format: 2\ncolors: []", 'format'];
        yield 'format as text' => ["format: '1'\ncolors: []", 'format'];
        yield 'entry is a word' => [$with('hello'), 'type', 2];
        yield 'unknown type' => [$with("{ type: user, path: [A], color: '#ff0000' }"), 'type', 2];
        yield 'path is a number' => [$with("{ type: customer, path: 7, color: '#ff0000' }"), 'path', 2];
        yield 'name is a number' => [$with("{ type: customer, path: [7], color: '#ff0000' }"), 'path', 2];
        yield 'path too long' => [$with("{ type: customer, path: [A, B], color: '#ff0000' }"), 'path', 2];
        yield 'name is no text' => [$with("{ type: customer, path: [!!binary /w==], color: '#ff0000' }"), 'path', 2];
        yield 'not a color' => [$with("{ type: customer, path: [A], color: red }"), 'color', 2];
        yield 'color is a number' => [$with("{ type: customer, path: [A], color: 123456 }"), 'color', 2];
        yield 'no color' => [$with("{ type: customer, path: [A] }"), 'color', 2];
    }

    private function node(string $type, int $id, string $name, ?string $color, ?string $parent = null, bool $locked = false): ColorNode
    {
        return new ColorNode($type, $id, $name, $color, self::$generated, $parent, true, $locked);
    }
}
