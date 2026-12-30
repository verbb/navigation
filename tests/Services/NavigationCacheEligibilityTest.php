<?php

declare(strict_types=1);

use Tests\Support\Fixtures\NavigationFixtureFactory as F;
use Tests\Support\Performance\QueryProfiler;
use Tests\Support\WebRequestSimulator as W;
use verbb\navigation\elements\Node;
use verbb\navigation\Navigation;
use verbb\navigation\services\NavigationCache;
use verbb\navigation\variables\NavigationVariable;

use yii\base\Behavior;

$inAutoMode = function(callable $callback): mixed {
    $settings = Navigation::$plugin->getSettings();
    $previous = $settings->cacheMode;
    $settings->cacheMode = NavigationCache::MODE_AUTO;

    try {
        return W::withAbsoluteUrl(Craft::$app->getSites()->getPrimarySite()->getBaseUrl(), $callback);
    } finally {
        $settings->cacheMode = $previous;
    }
};

$nodeQueries = static fn(array $profile): int => array_sum(array_filter(
    $profile['topPatterns'],
    static fn(string $sql): bool => str_contains($sql, '`navigation_nodes`'),
    ARRAY_FILTER_USE_KEY,
));

it('serves render() from the menu cache and still loads linked elements', function() use ($inAutoMode, $nodeQueries) {
    $menu = F::menu();
    $entries = F::entries(3);

    foreach ($entries as $entry) {
        F::entryNode($menu, $entry);
    }

    F::customNode($menu, 'Custom', '/custom');

    $inAutoMode(function() use ($menu, $nodeQueries) {
        $variable = new NavigationVariable();
        $cold = (string)$variable->render($menu->handle);
        $profile = QueryProfiler::profile(fn() => (string)$variable->render($menu->handle));

        expect($nodeQueries($profile))->toBe(0);
        expect($profile['queries'])->toBe(1);
        expect((string)$variable->render($menu->handle))->toBe($cold);
    });
});

it('loads linked elements before a cached withLinkedElements() read returns', function() use ($inAutoMode) {
    $menu = F::menu();
    $entries = F::entries(2);
    F::entryNode($menu, $entries[0]);
    F::entryNode($menu, $entries[1]);

    $inAutoMode(function() use ($menu, $entries) {
        $read = fn() => Node::find()->handle($menu->handle)->withLinkedElements()->all();
        $read();

        $nodes = null;
        $profile = QueryProfiler::profile(function() use ($read, &$nodes) {
            return $nodes = $read();
        });

        // One batch for the linked entries, none for the nodes.
        expect($profile['queries'])->toBe(1);

        foreach ($nodes as $node) {
            expect($node->hasResolvedElement())->toBeTrue();
        }

        $titles = QueryProfiler::profile(fn() => array_map(fn(Node $node) => $node->getElement()?->title, $nodes));
        expect($titles['queries'])->toBe(0);
        expect(array_map(fn(Node $node) => $node->getElement()?->id, $nodes))->toBe([$entries[0]->id, $entries[1]->id]);
    });
});

it('keeps a query cache-eligible after it has run', function(string $method) use ($inAutoMode) {
    $menu = F::menu();
    F::customNode($menu, 'One', '/one');
    F::customNode($menu, 'Two', '/two');

    $inAutoMode(function() use ($menu, $method) {
        Node::find()->handle($menu->handle)->all();

        $query = Node::find()->handle($menu->handle);
        $query->$method();

        expect(Navigation::$plugin->getNavigationCache()->shouldCacheQuery($query))->toBeTrue();

        $profile = QueryProfiler::profile(fn() => $query->all());
        expect($profile['queries'])->toBe(0);
        expect($profile['resultSize'])->toBe(2);
    });
})->with(['one', 'count', 'exists', 'ids']);

it('caches menu() reads but not reads scoped to another structure', function() use ($inAutoMode) {
    $menu = F::menu();
    $other = F::menu();
    F::customNode($menu, 'One', '/one');

    $inAutoMode(function() use ($menu, $other) {
        $cache = Navigation::$plugin->getNavigationCache();
        $menuElement = Navigation::$plugin->getMenus()->getMenuById($menu->id);

        expect($cache->shouldCacheQuery(Node::find()->menu($menuElement)))->toBeTrue();

        $foreign = Node::find()->handle($menu->handle);
        $foreign->structureId = $other->structureId;
        expect($cache->shouldCacheQuery($foreign))->toBeFalse();
    });
});

it('still refuses all-site reads once they have run', function() use ($inAutoMode) {
    F::existingSecondarySite();
    $menu = F::menu();
    F::customNode($menu, 'One', '/one');

    $inAutoMode(function() use ($menu) {
        $query = Node::find()->handle($menu->handle)->site('*');
        $query->exists();

        expect(Navigation::$plugin->getNavigationCache()->shouldCacheQuery($query))->toBeFalse();
    });
});

it('checks each query on its own criteria', function() use ($inAutoMode) {
    $menu = F::menu();

    $inAutoMode(function() use ($menu) {
        $cache = new NavigationCache();
        $query = fn() => Node::find()->handle($menu->handle);

        foreach (['first check', 'later check'] as $check) {
            expect($cache->shouldCacheQuery($query()))->toBeTrue($check);
            expect($cache->shouldCacheQuery($query()->title('One')))->toBeFalse($check);
            expect($cache->shouldCacheQuery($query()->orderBy('title')))->toBeFalse($check);
            expect($cache->shouldCacheQuery($query()->relatedTo(1)))->toBeFalse($check);
        }
    });
});

it('refuses queries filtered by a custom field', function(string $handle) use ($inAutoMode) {
    $menu = F::menu();

    $inAutoMode(function() use ($menu, $handle) {
        $cache = Navigation::$plugin->getNavigationCache();

        // Craft compiles field handles into its behavior once per process, so fields saved by a test
        // aren't on it. Stand in for it with a behavior that has two fields.
        $query = Node::find()->handle($menu->handle);
        $query->attachBehavior('customFields', new class() extends Behavior {
            public mixed $color = null;
            public mixed $criteria = null;
        });

        expect($cache->shouldCacheQuery($query))->toBeTrue();

        $query->getBehavior('customFields')->$handle = 'red';
        expect($cache->shouldCacheQuery($query))->toBeFalse();
        expect($cache->shouldCacheQuery(clone $query))->toBeFalse();
    });
})->with([
    'a normal handle' => 'color',
    // Craft's `getCriteria()` leaves this one out, because the query has a method of that name.
    'a handle matching a query getter' => 'criteria',
]);
