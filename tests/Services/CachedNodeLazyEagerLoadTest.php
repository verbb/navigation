<?php

declare(strict_types=1);

use craft\fieldlayoutelements\CustomField;
use craft\fields\Entries;
use craft\models\FieldLayoutTab;
use Tests\Support\Fixtures\NavigationFixtureFactory as F;
use Tests\Support\Performance\QueryProfiler;
use Tests\Support\WebRequestSimulator;
use verbb\navigation\elements\Node;
use verbb\navigation\Navigation;
use verbb\navigation\services\NavigationCache;
use verbb\navigation\variables\NavigationVariable;

beforeEach(function() {
    $this->previousCacheMode = Navigation::$plugin->getSettings()->cacheMode;
    Navigation::$plugin->getSettings()->cacheMode = NavigationCache::MODE_AUTO;
});

afterEach(function() {
    Navigation::$plugin->getSettings()->cacheMode = $this->previousCacheMode;
});

it('lets nodes read from the navigation cache batch eagerly() relation fields', function() {
    $section = F::entrySection();
    $entries = F::entries(3, $section);
    $field = new Entries(['name' => 'Featured', 'handle' => 'cachedFeatured' . uniqid(), 'sources' => ['section:' . $section->uid]]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    $elements = Craft::$app->getElements();

    $buildMenu = function(int $roots, int $children) use ($field, $entries, $elements) {
        $menu = F::menu();
        $layout = $menu->getFieldLayout();
        $layout->setTabs([
            new FieldLayoutTab([
                'layout' => $layout,
                'name' => 'Content',
                'elements' => [['type' => CustomField::class, 'fieldUid' => $field->uid]],
            ]),
        ]);
        expect(Navigation::$plugin->getMenus()->saveMenu($menu))->toBeTrue();
        $i = 0;

        for ($r = 0; $r < $roots; $r++) {
            $parent = F::customNode($menu, "Root {$r}", "/root-{$r}");

            foreach (array_merge([$parent], array_map(fn($c) => F::customNode($menu, "Root {$r} Child {$c}", "/root-{$r}/child-{$c}", $parent), range(1, $children))) as $node) {
                // Some nodes have no value, as in a real menu.
                $node->setFieldValue($field->handle, $i % 3 === 2 ? [] : [$entries[$i % 3]->id]);
                expect($elements->saveElement($node))->toBeTrue();
                $i++;
            }
        }

        return $menu;
    };

    $small = $buildMenu(2, 1);
    $large = $buildMenu(4, 2);

    // The stored values, read without the navigation cache.
    $expected = function($menu) use ($field): array {
        $ids = [];

        foreach (Node::find()->menuId($menu->id)->orderBy('lft')->all() as $node) {
            $ids[$node->id] = $node->getFieldValue($field->handle)->ids();
        }

        return $ids;
    };
    $expectedLarge = $expected($large);

    $siteUrl = Craft::$app->getSites()->getPrimarySite()->getBaseUrl();
    $siteId = Craft::$app->getSites()->getPrimarySite()->id;

    WebRequestSimulator::withAbsoluteUrl($siteUrl, function() use ($small, $large, $field, $siteId, $expectedLarge) {
        $variable = new NavigationVariable();

        // A header loop: level 1, then each node's children, reading the field on every node with eagerly().
        $read = function($menu) use ($variable, $field, $siteId): array {
            $ids = [];

            foreach ($variable->nodes(['handle' => $menu->handle, 'siteId' => $siteId])->level(1)->all() as $root) {
                $ids[$root->id] = array_map(fn($e) => $e->id, $root->getFieldValue($field->handle)->eagerly()->all());

                foreach ($root->getChildren() as $child) {
                    $ids[$child->id] = array_map(fn($e) => $e->id, $child->getFieldValue($field->handle)->eagerly()->all());
                }
            }

            ksort($ids);

            return $ids;
        };

        $read($small);
        $read($large);
        $smallProfile = QueryProfiler::profile(fn() => $read($small));
        $values = null;
        $largeProfile = QueryProfiler::profile(function() use ($read, $large, &$values) {
            return $values = $read($large);
        });

        ksort($expectedLarge);
        expect($values)->toBe($expectedLarge);
        expect($largeProfile['queries'])->toBeLessThanOrEqual($smallProfile['queries']);
    });
});

it('gives every node read from the navigation cache the hydrated list as its query result', function() {
    $menu = F::menu();
    F::wideCustomNodes($menu, 3, 2);
    $siteUrl = Craft::$app->getSites()->getPrimarySite()->getBaseUrl();
    $criteria = ['handle' => $menu->handle, 'siteId' => Craft::$app->getSites()->getPrimarySite()->id];

    WebRequestSimulator::withAbsoluteUrl($siteUrl, function() use ($criteria) {
        $variable = new NavigationVariable();
        $variable->nodes($criteria)->all();
        $warm = [];
        $profile = QueryProfiler::profile(function() use ($variable, $criteria, &$warm) {
            return $warm = $variable->nodes($criteria)->all();
        });

        expect($profile['queries'])->toBe(0)
            ->and($warm)->not->toBeEmpty();

        foreach ($warm as $node) {
            expect($node->elementQueryResult)->toHaveCount(count($warm));

            foreach ($warm as $index => $other) {
                expect($node->elementQueryResult[$index])->toBe($other);
            }
        }
    });
});
