<?php

declare(strict_types=1);

use craft\elements\Entry;
use craft\elements\User;
use Tests\Support\Fixtures\NavigationFixtureFactory as F;
use Tests\Support\Performance\QueryProfiler;
use verbb\navigation\elements\Node;
use verbb\navigation\Navigation;
use verbb\navigation\services\NavigationCache;

it('exports Full profile snapshots of linked elements without a query per element', function() {
    $elements = Craft::$app->getElements();
    $section = F::entrySection();
    $section->type = \craft\models\Section::TYPE_STRUCTURE;
    expect(Craft::$app->getEntries()->saveSection($section))->toBeTrue();
    $section = Craft::$app->getEntries()->getSectionById($section->id);
    [$parent] = F::entries(1, $section);
    $group = F::categoryGroup();
    [$parentCategory] = F::categories(1, $group);

    $users = [];

    foreach (range(1, 2) as $i) {
        $user = new User(['username' => uniqid('snapshot'), 'email' => uniqid('snapshot') . '@example.test']);
        expect($elements->saveElement($user))->toBeTrue();
        $users[] = $user;
    }

    // Authors stored out of ID order, and some entries with none.
    $authorSets = [[$users[0]->id], [$users[1]->id, $users[0]->id], []];
    $menu = F::menu();

    $link = function(int $count) use ($elements, $section, $parent, $group, $parentCategory, $menu, $authorSets) {
        foreach (F::entries($count, $section) as $i => $entry) {
            expect(Craft::$app->getStructures()->append($section->structureId, $entry, $parent))->toBeTrue();
            $entry = Entry::find()->id($entry->id)->status(null)->one();
            $entry->setAuthorIds($authorSets[$i % 3]);
            expect($elements->saveElement($entry, false))->toBeTrue();
            F::entryNode($menu, $entry);
        }

        foreach (F::categories($count, $group) as $category) {
            $category->setParentId($parentCategory->id);
            expect($elements->saveElement($category))->toBeTrue();
            F::categoryNode($menu, $category);
        }
    };

    $cache = Navigation::$plugin->getNavigationCache();
    $export = fn() => $cache->exportNodes(Node::find()->menuId($menu->id)->all(), NavigationCache::PROFILE_FULL);

    $link(2);
    // Warm Craft's section, field and category group caches so both exports count only their own queries.
    $export();
    $small = QueryProfiler::profile($export);
    $link(6);
    $export();

    $payload = null;
    $large = QueryProfiler::profile(function() use ($export, &$payload) {
        return $payload = $export();
    });

    // What each element serializes to when it's read on its own, the way the per-element path read it.
    $expected = array_map(function(array $node) use ($elements) {
        $element = $elements->getElementById($node['elementId'], null, $node['elementSiteId']);

        return $element->toArray();
    }, $payload['nodes']);

    expect($payload['nodes'])->toHaveCount(16)
        ->and(array_column($payload['nodes'], 'elementSnapshot'))->toEqual($expected);
    expect(array_filter(array_column(array_column($payload['nodes'], 'elementSnapshot'), 'authorIds')))->not->toBeEmpty();
    expect($large['queries'])->toBeLessThanOrEqual($small['queries']);
});
