<?php

declare(strict_types=1);

use craft\db\Query;
use craft\events\DeleteElementEvent;
use craft\services\Elements;
use Tests\Support\Fixtures\NavigationFixtureFactory as F;
use verbb\navigation\Navigation;
use verbb\navigation\elements\Node;
use verbb\navigation\helpers\ImportExportHelper;
use verbb\navigation\models\MenuSettings;
use yii\base\Event;

// Deleting a node that still has children makes Craft move every child up a level first, rewriting most of the
// structure each time. Replacing, publishing and discarding nodes delete the deepest first, so no node being deleted
// has children left.

// Two roots, each with two children that each have two children of their own (14 nodes).
function deepestFirstTree(MenuSettings $menu): array
{
    $roots = [];

    foreach (['A', 'B'] as $root) {
        $parent = F::customNode($menu, "Root {$root}", "/{$root}");
        $roots[] = $parent;

        foreach ([1, 2] as $child) {
            $childNode = F::customNode($menu, "Child {$root}{$child}", "/{$root}/{$child}", $parent);

            foreach ([1, 2] as $grandchild) {
                F::customNode($menu, "Grandchild {$root}{$child}{$grandchild}", "/{$root}/{$child}/{$grandchild}", $childNode);
            }
        }
    }

    return $roots;
}

// Runs $callback and returns, for each node deleted, whether it still had children in the structure at that point.
function deepestFirstDeletes(callable $callback): array
{
    $hadChildren = [];
    $handler = function(DeleteElementEvent $event) use (&$hadChildren) {
        if (!$event->element instanceof Node || !$event->element->structureId) {
            return;
        }

        $row = (new Query())
            ->select(['lft', 'rgt'])
            ->from(['{{%structureelements}}'])
            ->where(['structureId' => $event->element->structureId, 'elementId' => $event->element->id])
            ->one();

        if ($row) {
            $hadChildren[] = ((int)$row['rgt'] - (int)$row['lft']) > 1;
        }
    };

    Event::on(Elements::class, Elements::EVENT_BEFORE_DELETE_ELEMENT, $handler);

    try {
        $callback();
    } finally {
        Event::off(Elements::class, Elements::EVENT_BEFORE_DELETE_ELEMENT, $handler);
    }

    return $hadChildren;
}

function deepestFirstTitles(MenuSettings $menu): array
{
    return array_map(
        fn(Node $node) => str_repeat('-', (int)$node->level - 1) . $node->title,
        Node::find()->menuId($menu->id)->status(null)->all(),
    );
}

it('replaces a menu’s nodes on an update import without deleting any node that still has children', function() {
    $menu = F::menu();
    deepestFirstTree($menu);
    $before = deepestFirstTitles($menu);
    $export = ImportExportHelper::generateMenuExport($menu);

    $hadChildren = deepestFirstDeletes(function() use ($export, &$result) {
        $result = ImportExportHelper::importMenuFromJson($export, 'update');
    });

    expect($result->errors)->toBe([])
        ->and($result->nodesCreated)->toBe(14)
        ->and($hadChildren)->toHaveCount(14)
        ->and(array_filter($hadChildren))->toBe([])
        ->and(deepestFirstTitles($menu))->toBe($before);
});

it('replaces a menu whose first level is at its node limit on an update import', function() {
    $menu = F::menu();
    deepestFirstTree($menu);
    $menu->maxNodesSettings = [['level' => 1, 'max' => 2]];
    expect(Navigation::$plugin->getMenus()->saveMenu($menu))->toBeTrue();
    $menu = Navigation::$plugin->getMenus()->getMenuById($menu->id);
    $before = deepestFirstTitles($menu);

    $result = ImportExportHelper::importMenuFromJson(ImportExportHelper::generateMenuExport($menu), 'update');

    expect($result->errors)->toBe([])
        ->and($result->nodesCreated)->toBe(14)
        ->and(deepestFirstTitles($menu))->toBe($before);
});

it('still rejects an update import whose nodes are over a level’s node limit', function() {
    $menu = F::menu();
    deepestFirstTree($menu);
    F::customNode($menu, 'Root C', '/C');
    $before = deepestFirstTitles($menu);

    // An update import applies the exported menu settings too, so limit level 1 to two in the payload, under its three
    // roots.
    $export = ImportExportHelper::generateMenuExport($menu);
    $export['menu']['maxNodesSettings'] = [['level' => 1, 'max' => 2]];

    $result = ImportExportHelper::importMenuFromJson($export, 'update');
    $menu = Navigation::$plugin->getMenus()->getMenuById($menu->id);

    expect($result->hasImportErrors())->toBeTrue()
        ->and($menu->maxNodesSettings)->toBe([])
        ->and(deepestFirstTitles($menu))->toBe($before);
});

it('publishes a staged delete with descendants without deleting any node that still has children', function() {
    $menu = F::menu();
    [$rootA] = deepestFirstTree($menu);
    $siteId = (int)Craft::$app->getSites()->getPrimarySite()->id;
    $buildSessions = Navigation::$plugin->getBuildSessions();

    // Reload, so the root's structure position includes the children added after it.
    $rootA = Node::find()->id($rootA->id)->status(null)->one();
    $session = $buildSessions->getOrCreate($menu->id, $siteId);
    $buildSessions->stageDelete($session, $rootA, true);
    expect($buildSessions->getSession($menu->id, $siteId)->stagedDeletes)->toHaveCount(7);

    $hadChildren = deepestFirstDeletes(function() use ($buildSessions, $menu, $siteId, &$result) {
        $result = $buildSessions->publish($buildSessions->getSession($menu->id, $siteId));
    });

    expect($result['deletedCount'])->toBe(7)
        ->and($hadChildren)->toHaveCount(7)
        ->and(array_filter($hadChildren))->toBe([])
        ->and(deepestFirstTitles($menu))->toBe([
            'Root B',
            '-Child B1',
            '--Grandchild B11',
            '--Grandchild B12',
            '-Child B2',
            '--Grandchild B21',
            '--Grandchild B22',
        ]);
});

it('discards a pending deep duplicate without deleting any copy that still has children', function() {
    $menu = F::menu();
    [$rootA] = deepestFirstTree($menu);
    $siteId = (int)Craft::$app->getSites()->getPrimarySite()->id;
    $before = deepestFirstTitles($menu);
    $buildSessions = Navigation::$plugin->getBuildSessions();

    $duplicate = Navigation::$plugin->getNodes()->duplicateNodesForBuilder($menu->id, $siteId, [(int)$rootA->id], true, true);
    $session = $buildSessions->getOrCreate($menu->id, $siteId);
    $buildSessions->stageAddedNodes($session, $duplicate['duplicatedNodeIds']);
    $session = $buildSessions->getSession($menu->id, $siteId);
    expect($session->addedNodeIds)->toHaveCount(7);

    $hadChildren = deepestFirstDeletes(fn() => $buildSessions->discard($session));

    expect($hadChildren)->toHaveCount(7)
        ->and(array_filter($hadChildren))->toBe([])
        ->and($buildSessions->getSession($menu->id, $siteId))->toBeNull()
        ->and(deepestFirstTitles($menu))->toBe($before);
});

it('discards a pending deep duplicate on a level at its node limit', function() {
    $menu = F::menu();
    [$rootA] = deepestFirstTree($menu);
    $siteId = (int)Craft::$app->getSites()->getPrimarySite()->id;
    $before = deepestFirstTitles($menu);
    $buildSessions = Navigation::$plugin->getBuildSessions();

    $duplicate = Navigation::$plugin->getNodes()->duplicateNodesForBuilder($menu->id, $siteId, [(int)$rootA->id], true, true);
    $session = $buildSessions->getOrCreate($menu->id, $siteId);
    $buildSessions->stageAddedNodes($session, $duplicate['duplicatedNodeIds']);

    // The copy fills level 1 to the limit, so moving its children up into level 1 would breach it.
    $menu->maxNodesSettings = [['level' => 1, 'max' => 3]];
    expect(Navigation::$plugin->getMenus()->saveMenu($menu))->toBeTrue();

    $buildSessions->discard($buildSessions->getSession($menu->id, $siteId));

    expect($buildSessions->getSession($menu->id, $siteId))->toBeNull()
        ->and(deepestFirstTitles($menu))->toBe($before);
});

it('deletes a pending deep duplicate staged for deletion without deleting any copy that still has children', function() {
    $menu = F::menu();
    [$rootA] = deepestFirstTree($menu);
    $siteId = (int)Craft::$app->getSites()->getPrimarySite()->id;
    $before = deepestFirstTitles($menu);
    $buildSessions = Navigation::$plugin->getBuildSessions();

    $duplicate = Navigation::$plugin->getNodes()->duplicateNodesForBuilder($menu->id, $siteId, [(int)$rootA->id], true, true);
    $session = $buildSessions->getOrCreate($menu->id, $siteId);
    $buildSessions->stageAddedNodes($session, $duplicate['duplicatedNodeIds']);
    $copy = Node::find()->id($duplicate['duplicatedNodeIds'][0])->status(null)->one();
    expect((int)$copy->level)->toBe(1);

    $hadChildren = deepestFirstDeletes(fn() => $buildSessions->stageDelete($buildSessions->getSession($menu->id, $siteId), $copy, true));

    expect($hadChildren)->toHaveCount(7)
        ->and(array_filter($hadChildren))->toBe([])
        ->and($buildSessions->getSession($menu->id, $siteId)->addedNodeIds)->toBe([])
        ->and(deepestFirstTitles($menu))->toBe($before);
});
