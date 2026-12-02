<?php

declare(strict_types=1);

use Tests\Support\Fixtures\NavigationFixtureFactory as F;
use verbb\navigation\elements\Node;
use verbb\navigation\events\NavigationCacheInvalidationEvent;
use verbb\navigation\helpers\ImportExportHelper;
use verbb\navigation\Navigation;
use verbb\navigation\services\NavigationCache;
use yii\caching\TagDependency;

// Exports a menu of three roots with three children each.
function importBatchingPayload(): array
{
    $menu = F::menu();

    foreach (['A', 'B', 'C'] as $root) {
        $parent = F::customNode($menu, "Root {$root}", "/{$root}");

        foreach ([1, 2, 3] as $child) {
            F::customNode($menu, "Child {$root}{$child}", "/{$root}/{$child}", $parent);
        }
    }

    return ImportExportHelper::generateMenuExport($menu);
}

// Runs an import and returns its result, the cache invalidation events and the number of
// StructureLimits full-tree reads (`SELECT elementId AS id, lft, rgt, level FROM structureelements`).
function importBatchingRun(array $payload): array
{
    $events = [];
    $handler = function(NavigationCacheInvalidationEvent $event) use (&$events) {
        $events[] = $event;
    };

    $cache = Navigation::$plugin->getNavigationCache();
    $logger = Yii::getLogger();
    $db = Craft::$app->getDb();
    $previous = [$logger->flushInterval, $db->enableLogging, $db->enableProfiling];
    $logger->flushInterval = 0;
    $db->enableLogging = true;
    $db->enableProfiling = true;
    $offset = count($logger->getProfiling());
    $cache->on(NavigationCache::EVENT_INVALIDATE, $handler);

    try {
        $result = ImportExportHelper::importMenuFromJson($payload);
        $profiles = array_slice($logger->getProfiling(), $offset);
    } finally {
        $cache->off(NavigationCache::EVENT_INVALIDATE, $handler);
        [$logger->flushInterval, $db->enableLogging, $db->enableProfiling] = $previous;
    }

    $treeReads = count(array_filter($profiles, fn(array $profile) => str_contains((string)$profile['info'], 'FROM `structureelements`') && str_contains((string)$profile['info'], '`elementId` AS `id`')));

    return [$result, $events, $treeReads];
}

it('emits one cache invalidation event for a menu import', function() {
    [$result, $events] = importBatchingRun(importBatchingPayload());

    expect($result->errors)->toBe([])
        ->and($result->nodesCreated)->toBe(12)
        ->and($events)->toHaveCount(1)
        ->and($events[0]->menuUid)->toBe($result->menu->uid)
        ->and($events[0]->nodeId)->toBeNull()
        ->and($events[0]->tags)->toContain('navigation:menu:' . $result->menu->uid);
});

it('checks menu limits once per import instead of on every node', function() {
    $payload = importBatchingPayload();
    $payload['menu']['maxNodes'] = 100;
    $payload['menu']['maxLevels'] = 2;

    [$result, , $treeReads] = importBatchingRun($payload);

    expect($result->errors)->toBe([])
        ->and($result->nodesCreated)->toBe(12)
        ->and((int)Node::find()->menuId($result->menu->id)->count())->toBe(12)
        // One read before and one after the import for each of the menu's sites.
        ->and($treeReads)->toBe(2 * count($result->menu->getSiteIds()));
});

it('still rejects and rolls back an import that breaches a menu limit', function(string $setting, mixed $value) {
    $payload = importBatchingPayload();
    $payload['menu'][$setting] = $value;
    $menusBefore = count(Navigation::$plugin->getMenus()->getAllMenus());
    $nodesBefore = (int)Node::find()->site('*')->unique()->status(null)->count();

    [$result] = importBatchingRun($payload);
    Navigation::$plugin->getMenus()->resetCache();

    expect($result->hasImportErrors())->toBeTrue()
        ->and($result->nodesCreated)->toBe(0)
        ->and(count(Navigation::$plugin->getMenus()->getAllMenus()))->toBe($menusBefore)
        ->and((int)Node::find()->site('*')->unique()->status(null)->count())->toBe($nodesBefore);
})->with([
    'maximum nodes' => ['maxNodes', 5],
    'maximum levels' => ['maxLevels', 1],
    'maximum nodes for a level' => ['maxNodesSettings', [['level' => 2, 'max' => 2]]],
]);

it('emits no cache invalidation event when an import rolls back', function() {
    $payload = importBatchingPayload();
    $payload['menu']['maxNodes'] = 5;

    [$result, $events] = importBatchingRun($payload);

    expect($result->hasImportErrors())->toBeTrue()
        ->and($events)->toBe([]);
});

it('invalidates the existing menu once when an import replaces its nodes', function() {
    $menu = F::menu();
    $parent = F::customNode($menu, 'Old root', '/old');
    F::customNode($menu, 'Old child', '/old/child', $parent);
    $payload = ImportExportHelper::generateMenuExport($menu);
    $payload['nodes'] = importBatchingPayload()['nodes'];

    // A tree cached for this menu must not survive the replacement.
    $cache = Craft::$app->getCache();
    $menuTag = Navigation::$plugin->getNavigationCache()->menuTag($menu->uid);
    $cache->set('import-batching-tree', 'cached', 0, new TagDependency(['tags' => [$menuTag]]));

    $events = [];
    $handler = function(NavigationCacheInvalidationEvent $event) use (&$events) {
        $events[] = $event;
    };

    Navigation::$plugin->getNavigationCache()->on(NavigationCache::EVENT_INVALIDATE, $handler);

    try {
        $result = ImportExportHelper::importMenuFromJson($payload, 'update');
    } finally {
        Navigation::$plugin->getNavigationCache()->off(NavigationCache::EVENT_INVALIDATE, $handler);
    }

    expect($result->errors)->toBe([])
        ->and($result->menu->id)->toBe($menu->id)
        ->and(array_column(Node::find()->menuId($menu->id)->level(1)->all(), 'title'))->toBe(['Root A', 'Root B', 'Root C'])
        ->and($events)->toHaveCount(1)
        ->and($events[0]->menuUid)->toBe($menu->uid)
        ->and($events[0]->tags)->toContain($menuTag)
        ->and($cache->get('import-batching-tree'))->toBeFalse();
});

it('reports a committed import as saved when an invalidation listener throws', function() {
    $payload = importBatchingPayload();
    $handler = function() {
        throw new RuntimeException('Listener failed after the import committed.');
    };

    Navigation::$plugin->getNavigationCache()->on(NavigationCache::EVENT_INVALIDATE, $handler);

    try {
        $result = ImportExportHelper::importMenuFromJson($payload);
    } finally {
        Navigation::$plugin->getNavigationCache()->off(NavigationCache::EVENT_INVALIDATE, $handler);
    }

    Navigation::$plugin->getMenus()->resetCache();
    $saved = Navigation::$plugin->getMenus()->getMenuByHandle($result->menu?->handle ?? '');

    expect($result->errors)->toBe([])
        ->and($result->nodesCreated)->toBe(12)
        ->and($saved)->not->toBeNull()
        ->and((int)Node::find()->menuId($saved->id)->status(null)->count())->toBe(12)
        // The in-memory project config that Craft saves at the end of the request still holds the new menu.
        ->and(Craft::$app->getProjectConfig()->get('navigation.menus.' . $saved->uid))->not->toBeNull();
});
