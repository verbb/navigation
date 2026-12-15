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
use verbb\navigation\variables\NavigationVariable;

it('serializes relation fields in tree() without a query per node', function() {
    $primary = Craft::$app->getSites()->getPrimarySite();
    $secondary = NavigationFixtureFactory::secondarySite();
    $section = NavigationFixtureFactory::entrySection();
    [$live, $disabled, $pending, $disabledForSite, $trashed] = NavigationFixtureFactory::entries(5, $section);
    $elements = Craft::$app->getElements();

    $disabled->enabled = false;
    $pending->postDate = new DateTime('+1 week');
    expect($elements->saveElement($disabled))->toBeTrue();
    expect($elements->saveElement($pending))->toBeTrue();
    $disabledForSite->setEnabledForSite([$primary->id => false, $secondary->id => true]);
    expect($elements->saveElement($disabledForSite))->toBeTrue();

    $field = new Entries(['name' => 'Related entries', 'handle' => 'treeEntries' . uniqid(), 'sources' => ['section:' . $section->uid]]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();

    $group = NavigationFixtureFactory::categoryGroup();
    [$parentCategory, $childCategory, $otherCategory] = NavigationFixtureFactory::categories(3, $group);
    $childCategory->setParentId($parentCategory->id);
    expect($elements->saveElement($childCategory))->toBeTrue();

    $categoryField = new Categories(['name' => 'Related categories', 'handle' => 'treeCategories' . uniqid(), 'source' => 'group:' . $group->uid, 'maintainHierarchy' => true]);
    expect(Craft::$app->getFields()->saveField($categoryField))->toBeTrue();

    $related = [$live->id, $disabled->id, $pending->id, $disabledForSite->id, $trashed->id];

    // Half the nodes are children, so a filtered tree still has to serialize nodes outside its result.
    $buildMenu = function(int $count) use ($field, $categoryField, $related, $otherCategory, $childCategory, $elements) {
        $menu = NavigationFixtureFactory::menu();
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

        $parent = null;

        for ($i = 0; $i < $count; $i++) {
            $node = NavigationFixtureFactory::customNode($menu, "Item {$i}", "/item-{$i}", $i % 2 ? $parent : null);
            $rotated = array_merge(array_slice($related, $i % 5), array_slice($related, 0, $i % 5));
            $node->setFieldValue($field->handle, $i === 3 ? [] : $rotated);
            $node->setFieldValue($categoryField->handle, $i % 2 ? [$otherCategory->id, $childCategory->id] : [$childCategory->id]);
            expect($elements->saveElement($node))->toBeTrue();
            $parent = $i % 2 ? $parent : $node;
        }

        return $menu;
    };

    $small = $buildMenu(2);
    $large = $buildMenu(8);
    expect($elements->deleteElement($trashed))->toBeTrue();

    $flatten = function(array $tree) use (&$flatten): array {
        $out = [];

        foreach ($tree as $item) {
            $out[$item['id']] = $item;
            $out += $flatten($item['children'] ?? []);
        }

        return $out;
    };

    $variable = new NavigationVariable();

    foreach ([$primary, $secondary] as $site) {
        $expected = [];

        foreach (Node::find()->menuId($large->id)->siteId($site->id)->all() as $node) {
            $expected[$node->id] = $node->toArray([$field->handle, $categoryField->handle]);
        }

        expect($expected)->toHaveCount(8);

        $criteria = fn($menu) => ['handle' => $menu->handle, 'siteId' => $site->id];

        // Prime the menu cache, then compare warm reads.
        $variable->tree($criteria($small));
        $variable->tree($criteria($large));
        $smallProfile = QueryProfiler::profile(fn() => $variable->tree($criteria($small)));
        $tree = null;
        $largeProfile = QueryProfiler::profile(function() use ($variable, $criteria, $large, &$tree) {
            return $tree = $variable->tree($criteria($large));
        });

        $flat = $flatten($tree);
        expect(array_keys($flat))->toEqualCanonicalizing(array_keys($expected));

        foreach ($expected as $id => $values) {
            expect($flat[$id][$field->handle])->toBe($values[$field->handle]);
            expect($flat[$id][$categoryField->handle])->toBe($values[$categoryField->handle]);
        }

        expect($largeProfile['queries'])->toBe($smallProfile['queries']);

        // A filtered tree serializes the wired children too.
        $levelOne = $flatten($variable->tree($criteria($large) + ['level' => 1]));
        expect(array_keys($levelOne))->toEqualCanonicalizing(array_keys($expected));

        foreach ($expected as $id => $values) {
            expect($levelOne[$id][$field->handle])->toBe($values[$field->handle]);
        }

        // A caller's own `with` keeps its criteria on an uncached read, as before.
        $own = [];

        foreach (Node::find()->menuId($large->id)->siteId($site->id)->with([$field->handle])->all() as $node) {
            $own[$node->id] = $node->toArray([$field->handle])[$field->handle];
        }

        $query = Node::find()->menuId($large->id)->siteId($site->id)->with([$field->handle])->withNavigationCache(false);
        $withTree = $flatten($variable->tree($query));
        expect(array_keys($withTree))->toEqualCanonicalizing(array_keys($own));
        expect(array_filter($own, fn($ids, $id) => $ids !== $expected[$id][$field->handle], ARRAY_FILTER_USE_BOTH))->not->toBeEmpty();

        foreach ($own as $id => $ids) {
            expect($withTree[$id][$field->handle])->toBe($ids);
        }

        // Nodes read afterwards still get live-only element queries.
        $value = Node::find()->menuId($large->id)->siteId($site->id)->one()->getFieldValue($field->handle);
        expect($value)->toBeInstanceOf(ElementQueryInterface::class);
    }
});
