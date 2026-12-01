<?php

declare(strict_types=1);

use craft\elements\db\ElementQuery;
use craft\models\GqlSchema;
use craft\helpers\StringHelper;
use Tests\Support\Fixtures\NavigationFixtureFactory as F;
use verbb\navigation\elements\db\MenuQuery as MenuElementQuery;
use verbb\navigation\elements\Menu;
use verbb\navigation\gql\queries\MenuQuery;
use verbb\navigation\gql\types\generators\MenuGenerator;
use verbb\navigation\helpers\Gql as NavigationGqlHelper;
use verbb\navigation\models\MenuSettings;
use verbb\navigation\models\MenuSiteSettings;
use verbb\navigation\Navigation;
use yii\base\Event;

afterEach(function(): void {
    Craft::$app->getGql()->setActiveSchema(null);
});

/**
 * Runs the Navigation parts of a GraphQL schema build for a schema, the way Craft prebuilds it
 * on every uncached request, and counts the Menu element queries they run.
 */
function gqlMenuSchemaBuild(array $scope): array
{
    $schema = new GqlSchema(['name' => 'Menu schema build', 'scope' => $scope]);
    Craft::$app->getGql()->setActiveSchema($schema);
    Navigation::$plugin->getMenus()->resetCache();

    $menuQueries = 0;
    $onPrepare = function() use (&$menuQueries) { $menuQueries++; };
    Event::on(MenuElementQuery::class, ElementQuery::EVENT_BEFORE_PREPARE, $onPrepare);

    try {
        $types = array_keys(MenuGenerator::generateTypes());
        $queries = array_keys(MenuQuery::getQueries());
    } finally {
        Event::off(MenuElementQuery::class, ElementQuery::EVENT_BEFORE_PREPARE, $onPrepare);
    }

    sort($types);
    sort($queries);

    return ['menuQueries' => $menuQueries, 'types' => $types, 'queries' => $queries];
}

function gqlMenuSchemaMenus(int $count): array
{
    $menus = [];

    for ($i = 0; $i < $count; $i++) {
        $menus[] = F::menu();
    }

    return $menus;
}

it('runs no Menu element queries for a schema without Navigation access', function() {
    gqlMenuSchemaMenus(4);
    $site = Craft::$app->getSites()->getPrimarySite();

    $build = gqlMenuSchemaBuild(['sites.' . $site->uid . ':read']);

    expect($build['menuQueries'])->toBe(0);
    expect($build['types'])->toBe([]);
    expect($build['queries'])->toBe([]);
});

it('loads the Menu elements a schema can read in one query per schema step', function(string $access) {
    $menus = gqlMenuSchemaMenus(4);
    $site = Craft::$app->getSites()->getPrimarySite();
    $scope = ['sites.' . $site->uid . ':read'];
    $readable = $access === 'all menus' ? $menus : [$menus[1], $menus[3]];

    if ($access === 'all menus') {
        $scope[] = 'navigationMenus.all:read';
    } else {
        foreach ($readable as $menu) {
            $scope[] = 'navigationMenus.' . $menu->uid . ':read';
        }
    }

    $build = gqlMenuSchemaBuild($scope);

    // Every menu in the install is readable with "all menus", including any other tests' menus.
    $expectedTypes = array_map(fn($menu) => $menu->handle . '_Menu', $access === 'all menus' ? Navigation::$plugin->getMenus()->getAllMenus() : $readable);
    sort($expectedTypes);

    // One query in MenuGenerator and one in MenuQuery, however many menus there are.
    expect($build['menuQueries'])->toBe(2);
    expect($build['types'])->toBe($expectedTypes);
    expect(array_values(array_diff($build['queries'], ['navigationContext', 'navigationMenuBreadcrumbs'])))->toBe($expectedTypes);
})->with(['some menus', 'all menus']);

it('keeps the Menu element queries of an uncached request constant as menus are added', function(string $access) {
    $site = Craft::$app->getSites()->getPrimarySite();
    $scope = ['sites.' . $site->uid . ':read'];

    if ($access === 'all menus') {
        $scope[] = 'navigationMenus.all:read';
    }

    $counts = [];

    foreach ([1, 5] as $added) {
        gqlMenuSchemaMenus($added);
        Navigation::$plugin->getMenus()->resetCache();
        Craft::$app->getGql()->flushCaches();

        $schema = new GqlSchema(['name' => 'Ping', 'scope' => $scope]);
        $menuQueries = 0;
        $onPrepare = function() use (&$menuQueries) { $menuQueries++; };
        Event::on(MenuElementQuery::class, ElementQuery::EVENT_BEFORE_PREPARE, $onPrepare);

        try {
            // A unique comment misses Craft's GraphQL result cache, so the schema is built.
            $result = Craft::$app->getGql()->executeQuery($schema, '# ' . uniqid('', true) . "\n{ ping }");
        } finally {
            Event::off(MenuElementQuery::class, ElementQuery::EVENT_BEFORE_PREPARE, $onPrepare);
        }

        expect($result['data']['ping'] ?? null)->toBe('pong');
        $counts[] = $menuQueries;
    }

    expect($counts)->toBe($access === 'all menus' ? [2, 2] : [0, 0]);
})->with(['no Navigation access', 'all menus']);

/**
 * The type and query names the per-menu loops in MenuGenerator and MenuQuery gave before they
 * were batched, kept here as the reference for the batched code.
 */
function gqlMenuSchemaPerMenuReference(): array
{
    $types = [];

    foreach (Navigation::$plugin->getMenus()->getAllMenus() as $nav) {
        $menu = Menu::find()->id($nav->id)->status(null)->one();

        if (!$menu) {
            continue;
        }

        $requiredContexts = Menu::gqlScopesByContext($menu);

        if (!NavigationGqlHelper::isSchemaAwareOf($requiredContexts) && !NavigationGqlHelper::canSchema('navigationMenus.all') && !NavigationGqlHelper::canSchema('navigationNavs.all')) {
            continue;
        }

        $types[] = Menu::gqlTypeNameByContext($menu);
    }

    $queries = [];

    if (NavigationGqlHelper::canQueryNavigation()) {
        foreach (Navigation::$plugin->getMenus()->getAllMenus() as $nav) {
            if (!NavigationGqlHelper::canQueryMenu($nav)) {
                continue;
            }

            $menu = Menu::find()->id($nav->id)->status(null)->one();

            if (!$menu) {
                continue;
            }

            $queries[] = $menu->getGqlTypeName();
        }

        $queries[] = 'navigationContext';
        $queries[] = 'navigationMenuBreadcrumbs';
    }

    return ['types' => $types, 'queries' => $queries];
}

it('generates the same types and queries as the per-menu loop, for disabled and other-site menus', function(string $access) {
    $primary = Craft::$app->getSites()->getPrimarySite();
    $secondary = F::secondarySite();
    [$enabled, $disabled] = gqlMenuSchemaMenus(2);

    // A Menu element disabled globally and on the primary site. Menus have no statuses, so it
    // still loads; both loops must treat it the same way.
    Craft::$app->getDb()->createCommand()->update('{{%elements}}', ['enabled' => false], ['id' => $disabled->id])->execute();
    Craft::$app->getDb()->createCommand()->update('{{%elements_sites}}', ['enabled' => false], ['elementId' => $disabled->id, 'siteId' => $primary->id])->execute();
    expect(Menu::find()->id($disabled->id)->status(null)->one()?->enabled)->toBeFalse();

    // A menu set up only for the secondary site, with no element row on the primary site.
    $handle = 'secondaryOnly' . StringHelper::randomString(6);
    $otherSite = new MenuSettings(['name' => 'Secondary only', 'handle' => $handle, 'instructions' => '', 'sortOrder' => 1, 'uid' => StringHelper::UUID()]);
    $otherSite->setSiteSettings([new MenuSiteSettings(['siteId' => $secondary->id, 'enabled' => true])]);
    expect(Navigation::$plugin->getMenus()->saveMenu($otherSite))->toBeTrue();
    $otherSite = Navigation::$plugin->getMenus()->getMenuByHandle($handle);

    // Menu elements are supported on every site whatever the menu's site settings, so remove the
    // primary-site row directly to reach the loops' missing-element branch.
    Craft::$app->getDb()->createCommand()->delete('{{%elements_sites}}', ['elementId' => $otherSite->id, 'siteId' => $primary->id])->execute();
    expect(Menu::find()->id($otherSite->id)->siteId($primary->id)->status(null)->one())->toBeNull();

    $scope = ['sites.' . $primary->uid . ':read'];
    $scope = array_merge($scope, match ($access) {
        'all menus' => ['navigationMenus.all:read'],
        'legacy all navs' => ['navigationNavs.all:read'],
        'each menu' => array_map(fn($menu) => 'navigationMenus.' . $menu->uid . ':read', [$enabled, $disabled, $otherSite]),
        'legacy each nav' => array_map(fn($menu) => 'navigationNavs.' . $menu->uid . ':read', [$enabled, $disabled, $otherSite]),
    });

    Craft::$app->getGql()->setActiveSchema(new GqlSchema(['name' => 'Parity', 'scope' => $scope]));
    Navigation::$plugin->getMenus()->resetCache();
    $reference = gqlMenuSchemaPerMenuReference();

    // Keys in the order the schema gets them, unsorted.
    expect(array_keys(MenuGenerator::generateTypes()))->toBe($reference['types']);
    expect(array_keys(MenuQuery::getQueries()))->toBe($reference['queries']);

    // The fixtures reach both branches: the disabled menu is exposed, the other-site menu isn't.
    expect($reference['queries'])->toContain($disabled->handle . '_Menu');
    expect($reference['queries'])->not->toContain($otherSite->handle . '_Menu');
})->with(['all menus', 'legacy all navs', 'each menu', 'legacy each nav']);
