<?php

declare(strict_types=1);

use Tests\Support\Fixtures\NavigationFixtureFactory as F;
use Tests\Support\Performance\QueryProfiler;
use verbb\navigation\elements\Node;
use verbb\navigation\Navigation;

it('validates nodes after a structure save without a query per node', function() {
    $profileFor = function(int $roots, int $children): array {
        $menu = F::menu();
        $nodes = F::wideCustomNodes($menu, $roots, $children);
        $siteId = (int)$nodes[0]->siteId;
        $rootNodes = array_values(array_filter($nodes, fn(Node $node) => (int)$node->level === 1));

        // The builder posts the whole tree. Drag the last root to the top.
        $order = [end($rootNodes), ...array_slice($rootNodes, 0, -1)];
        $moves = [];
        $prevRootId = null;

        foreach ($order as $root) {
            $moves[] = ['elementId' => $root->id, 'parentId' => null, 'prevId' => $prevRootId];
            $prevRootId = $root->id;
            $prevChildId = null;

            foreach ($nodes as $node) {
                if ((int)$node->level === 2 && $node->getParent()?->id === $root->id) {
                    $moves[] = ['elementId' => $node->id, 'parentId' => $root->id, 'prevId' => $prevChildId];
                    $prevChildId = $node->id;
                }
            }
        }

        $buildSessions = Navigation::$plugin->getBuildSessions();
        $profile = QueryProfiler::profile(fn() => $buildSessions->publish($buildSessions->getOrCreate($menu->id, $siteId), true, $moves));

        $expected = array_map(fn(array $move) => [$move['elementId'], $move['parentId']], $moves);
        $actual = array_map(fn(Node $node) => [$node->id, $node->getParent()?->id], Node::find()->menuId($menu->id)->siteId($siteId)->status(null)->all());
        expect($actual)->toBe($expected);

        return $profile;
    };

    // The first publish warms Craft's own caches
    $profileFor(2, 2);
    $small = $profileFor(2, 2);
    $large = $profileFor(5, 5);

    fwrite(STDERR, "\nStructure save queries: " . json_encode(['6 nodes' => $small['queries'], '30 nodes' => $large['queries']]) . "\n");
    expect($large['queries'] - $small['queries'])->toBeLessThanOrEqual(2);
})->group('perf');
