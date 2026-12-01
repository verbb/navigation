<?php

declare(strict_types=1);

use craft\elements\db\ElementQueryInterface;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Categories;
use craft\fields\Entries;
use craft\models\FieldLayoutTab;
use Tests\Support\Fixtures\NavigationFixtureFactory;
use Tests\Support\Performance\QueryProfiler;
use verbb\navigation\elements\Node;
use verbb\navigation\Navigation;
use verbb\navigation\services\NavigationCache;

it('serializes relation fields for the cache without a query per node', function(string $profile) {
    $primary = Craft::$app->getSites()->getPrimarySite();
    $secondary = NavigationFixtureFactory::secondarySite();
    $menu = NavigationFixtureFactory::menu();
    $section = NavigationFixtureFactory::entrySection();
    [$live, $disabled, $pending, $disabledForSite, $trashed] = NavigationFixtureFactory::entries(5, $section);

    $disabled->enabled = false;
    $pending->postDate = new DateTime('+1 week');
    $elements = Craft::$app->getElements();

    expect($elements->saveElement($disabled))->toBeTrue();
    expect($elements->saveElement($pending))->toBeTrue();

    $disabledForSite->setEnabledForSite([$primary->id => false, $secondary->id => true]);
    expect($elements->saveElement($disabledForSite))->toBeTrue();

    $field = new Entries([
        'name' => 'Related entries',
        'handle' => 'relatedEntries' . uniqid(),
        'sources' => ['section:' . $section->uid],
    ]);

    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();

    // "Maintain hierarchy" fills in unselected ancestors, which Craft's Categories field
    // does through its own eager-loading map, so it gets its own payload comparison.
    $group = NavigationFixtureFactory::categoryGroup();
    [$parentCategory, $childCategory, $otherCategory] = NavigationFixtureFactory::categories(3, $group);
    $childCategory->setParentId($parentCategory->id);
    expect($elements->saveElement($childCategory))->toBeTrue();

    $categoryField = new Categories([
        'name' => 'Related categories',
        'handle' => 'relatedCategories' . uniqid(),
        'source' => 'group:' . $group->uid,
        'maintainHierarchy' => true,
    ]);

    expect(Craft::$app->getFields()->saveField($categoryField))->toBeTrue();

    $layout = $menu->getFieldLayout();
    $layout->setTabs([
        new FieldLayoutTab([
            'layout' => $layout,
            'name' => 'Content',
            'elements' => [
                ['type' => CustomField::class, 'fieldUid' => $field->uid],
                ['type' => CustomField::class, 'fieldUid' => $categoryField->uid],
            ],
        ]),
    ]);

    expect(Navigation::$plugin->getMenus()->saveMenu($menu))->toBeTrue();

    // Each node relates the same entries in a different order, so a batch that loses
    // per-node ordering or drops non-live relations shows up as a payload difference.
    $related = [$live->id, $disabled->id, $pending->id, $disabledForSite->id, $trashed->id];

    for ($i = 0; $i < 8; $i++) {
        $node = NavigationFixtureFactory::customNode($menu, "Item {$i}", "/item-{$i}");
        $rotated = array_merge(array_slice($related, $i % 5), array_slice($related, 0, $i % 5));
        $node->setFieldValue($field->handle, $i === 7 ? [] : $rotated);
        $node->setFieldValue($categoryField->handle, $i % 2 ? [$otherCategory->id, $childCategory->id] : [$childCategory->id]);

        expect($elements->saveElement($node))->toBeTrue();
    }

    expect($elements->deleteElement($trashed))->toBeTrue();

    $cache = Navigation::$plugin->getNavigationCache();

    foreach ([$primary, $secondary] as $site) {
        $fetch = fn() => Node::find()->menuId($menu->id)->siteId($site->id)->status(null)->all();

        $expected = array_map(fn(Node $node) => $node->getSerializedFieldValues(), $fetch());
        expect($expected)->toHaveCount(8);
        expect($expected[0][$field->handle])->toBe([$live->id, $disabled->id, $pending->id, $disabledForSite->id]);
        expect($expected[0][$categoryField->handle])->toContain($parentCategory->id, $childCategory->id);

        $nodes = $fetch();
        $payload = null;
        $result = QueryProfiler::profile(function() use ($cache, $nodes, $profile, &$payload) {
            return $payload = $cache->exportNodes($nodes, $profile);
        });
        $fewNodes = array_slice($fetch(), 0, 2);
        $fewResult = QueryProfiler::profile(fn() => $cache->exportNodes($fewNodes, $profile));

        expect(array_column($payload['nodes'], 'fieldValues'))->toBe($expected);
        expect($result['queries'])->toBe($fewResult['queries']);

        // The nodes handed back to templates keep their live-only element queries.
        $value = $nodes[0]->getFieldValue($field->handle);

        expect($value)->toBeInstanceOf(ElementQueryInterface::class);
        expect($value->ids())->toBe($site->id === $primary->id ? [$live->id] : [$live->id, $disabledForSite->id]);
    }
})->with([
    'standard' => NavigationCache::PROFILE_STANDARD,
    'full' => NavigationCache::PROFILE_FULL,
]);
