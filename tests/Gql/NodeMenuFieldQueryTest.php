<?php

declare(strict_types=1);

use craft\helpers\Gql as CraftGql;
use Tests\Support\Fixtures\NavigationFixtureFactory;
use Tests\Support\Performance\QueryProfiler;
use verbb\navigation\elements\Menu;
use verbb\navigation\elements\Node;
use verbb\navigation\models\MenuSettings;
use verbb\navigation\Navigation;
use verbb\navigation\services\NavigationCache;

afterEach(function(): void {
    Craft::$app->getGql()->setActiveSchema(null);
});

function menuFieldTestMenu(int $roots): MenuSettings
{
    $menu = NavigationFixtureFactory::menu();

    for ($i = 1; $i <= $roots; $i++) {
        $parent = NavigationFixtureFactory::customNode($menu, "Root {$i}", "/root-{$i}");
        NavigationFixtureFactory::customNode($menu, "Child {$i}", "/root-{$i}/child", $parent);
    }

    return $menu;
}

function menuFieldTestQueries(string $handle, string $fields): array
{
    $general = Craft::$app->getConfig()->getGeneral();
    $previousCaching = $general->enableGraphqlCaching;
    $general->enableGraphqlCaching = false;

    try {
        $schema = CraftGql::createFullAccessSchema();
        $query = <<<GQL
        query(\$handle: String!) {
          navigationNodes(menuHandle: \$handle, level: 1, withNodeHierarchy: true) {
            {$fields}
            children {
              {$fields}
            }
          }
        }
        GQL;
        $result = null;

        $profile = QueryProfiler::profile(function() use ($schema, $query, $handle, &$result) {
            $result = Craft::$app->getGql()->executeQuery($schema, $query, ['handle' => $handle]);

            return $result;
        });
    } finally {
        $general->enableGraphqlCaching = $previousCaching;
    }

    if (!empty($result['errors'])) {
        throw new RuntimeException('GraphQL query failed: ' . json_encode($result['errors']));
    }

    return [$profile['queries'], $result['data']['navigationNodes'] ?? []];
}

it('resolves menu identity fields without a query per node', function() {
    $deltas = [];

    foreach ([3, 9] as $roots) {
        $menu = menuFieldTestMenu($roots);
        $menuName = Craft::$app->getElements()->getElementById($menu->id, Menu::class)?->title;

        // Warm schema and type caches so both runs pay the same fixed costs.
        menuFieldTestQueries($menu->handle, 'id title');
        [$baseQueries] = menuFieldTestQueries($menu->handle, 'id title');
        [$menuQueries, $nodes] = menuFieldTestQueries($menu->handle, 'id title menuHandle menuName navHandle navName');

        expect($nodes)->toHaveCount($roots);

        foreach ($nodes as $node) {
            foreach ([$node, ...$node['children']] as $item) {
                expect($item['menuHandle'])->toBe($menu->handle);
                expect($item['navHandle'])->toBe($menu->handle);
                expect($item['menuName'])->toBe($menuName);
                expect($item['navName'])->toBe($menuName);
            }
        }

        $deltas[$roots] = $menuQueries - $baseQueries;
    }

    // Menu fields cost a fixed number of queries, however many nodes ask for them.
    expect($deltas[9])->toBe($deltas[3]);
    expect($deltas[9])->toBeLessThanOrEqual(2);
});

it('loads the menu once for every node from the same read', function() {
    $menu = menuFieldTestMenu(4);
    $nodes = Node::find()->menuId($menu->id)->all();

    expect($nodes)->toHaveCount(8);

    $profile = QueryProfiler::profile(function() use ($nodes) {
        $handles = [];

        foreach ($nodes as $node) {
            $handles[] = $node->getMenu()?->getMenuHandle();
            $handles[] = $node->getMenu()?->getMenuHandle();
        }

        return $handles;
    });

    expect($profile['queries'])->toBeLessThanOrEqual(1);
    expect(array_unique(array_map(fn(Node $node) => $node->getMenu()?->getMenuHandle(), $nodes)))->toBe([$menu->handle]);
});

it('reads a node menu on its own for nodes outside a query batch', function() {
    $menu = menuFieldTestMenu(1);
    $node = new Node(['menuId' => $menu->id, 'siteId' => Craft::$app->getSites()->getPrimarySite()->id]);

    expect($node->getMenu()?->getMenuHandle())->toBe($menu->handle);
});

it('does not reuse a loaded menu once the node points at another site', function() {
    $secondary = NavigationFixtureFactory::secondarySite();
    $menu = menuFieldTestMenu(1);
    $node = Node::find()->menuId($menu->id)->siteId(Craft::$app->getSites()->getPrimarySite()->id)->one();

    expect($node->getMenu()?->siteId)->toBe(Craft::$app->getSites()->getPrimarySite()->id);

    $node->siteId = $secondary->id;
    expect($node->getMenu()?->siteId)->toBe($secondary->id);
});

it('loads the menu once for nodes rebuilt from the tree cache', function() {
    $menu = menuFieldTestMenu(3);
    $cache = Navigation::$plugin->getNavigationCache();
    $nodes = Node::find()->menuId($menu->id)->withNodeHierarchy(false)->all();
    $nodes = $cache->hydrateNodes($cache->exportNodes($nodes, NavigationCache::PROFILE_STANDARD));

    expect($nodes)->toHaveCount(6);

    $profile = QueryProfiler::profile(fn() => array_map(fn(Node $node) => $node->getMenu()?->getMenuHandle(), $nodes));

    expect($profile['queries'])->toBeLessThanOrEqual(1);
    expect(array_unique(array_map(fn(Node $node) => $node->getMenu()?->getMenuHandle(), $nodes)))->toBe([$menu->handle]);
});

it('loads only the menu a node asks for when a read spans several menus', function() {
    $first = menuFieldTestMenu(2);
    $second = menuFieldTestMenu(2);
    $nodes = Node::find()->menuId([$first->id, $second->id])->withNodeHierarchy(false)->all();

    expect($nodes)->toHaveCount(8);

    $firstNodes = array_values(array_filter($nodes, fn(Node $node) => $node->menuId === $first->id));
    $secondNodes = array_values(array_filter($nodes, fn(Node $node) => $node->menuId === $second->id));

    $profile = QueryProfiler::profile(fn() => array_map(fn(Node $node) => $node->getMenu()?->getMenuHandle(), $firstNodes));
    expect($profile['queries'])->toBeLessThanOrEqual(1);

    $profile = QueryProfiler::profile(fn() => array_map(fn(Node $node) => $node->getMenu()?->getMenuHandle(), $secondNodes));
    expect($profile['queries'])->toBeLessThanOrEqual(1);
    expect(array_unique(array_map(fn(Node $node) => $node->getMenu()?->getMenuHandle(), $secondNodes)))->toBe([$second->handle]);
});
