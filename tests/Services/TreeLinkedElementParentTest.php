<?php

declare(strict_types=1);

use craft\elements\Entry;
use craft\elements\User;
use Tests\Support\Fixtures\NavigationFixtureFactory as F;
use Tests\Support\Performance\QueryProfiler;
use verbb\navigation\variables\NavigationVariable;

it('serializes tree() linked structure entries without a query per entry', function() {
    $section = F::entrySection();
    $section->type = \craft\models\Section::TYPE_STRUCTURE;
    expect(Craft::$app->getEntries()->saveSection($section))->toBeTrue();
    $section = Craft::$app->getEntries()->getSectionById($section->id);
    [$parent] = F::entries(1, $section);
    $menu = F::menu();
    $variable = new NavigationVariable();
    $read = fn() => $variable->tree($menu->handle, ['withLinkedElements' => true]);

    // Serializing an entry reads its parent, which nested entries resolve with a query.
    $link = function(int $count) use ($section, $parent, $menu) {
        foreach (F::entries($count, $section) as $entry) {
            expect(Craft::$app->getStructures()->append($section->structureId, $entry, $parent))->toBeTrue();
            F::entryNode($menu, $entry);
        }
    };

    $link(2);
    // Warm the menu cache and Craft's section and field caches so both reads count only the tree's own queries.
    $read();
    $small = QueryProfiler::profile($read);
    $link(6);
    $read();

    $tree = null;
    $large = QueryProfiler::profile(function() use ($read, &$tree) {
        return $tree = $read();
    });

    expect($tree)->toHaveCount(8)
        ->and(array_column(array_column($tree, 'element'), 'parentId'))->toBe(array_fill(0, 8, $parent->id));
    expect($large['queries'])->toBeLessThanOrEqual($small['queries']);
});

it('serializes linked structure entries under a filtered tree() without a query per entry', function() {
    $section = F::entrySection();
    $section->type = \craft\models\Section::TYPE_STRUCTURE;
    expect(Craft::$app->getEntries()->saveSection($section))->toBeTrue();
    $section = Craft::$app->getEntries()->getSectionById($section->id);
    [$parent] = F::entries(1, $section);
    $menu = F::menu();
    $root = F::customNode($menu, 'Root', '/root');
    $variable = new NavigationVariable();
    // A level 1 tree selects the root but still serializes its nested children.
    $read = fn() => $variable->tree(['handle' => $menu->handle, 'level' => 1], ['withLinkedElements' => true]);

    $link = function(int $count) use ($section, $parent, $menu, $root) {
        foreach (F::entries($count, $section) as $entry) {
            expect(Craft::$app->getStructures()->append($section->structureId, $entry, $parent))->toBeTrue();
            F::entryNode($menu, $entry, $root);
        }
    };

    $link(2);
    $read();
    $small = QueryProfiler::profile($read);
    $link(6);
    $read();

    $tree = null;
    $large = QueryProfiler::profile(function() use ($read, &$tree) {
        return $tree = $read();
    });

    expect($tree)->toHaveCount(1)
        ->and($tree[0]['children'])->toHaveCount(8)
        ->and(array_column(array_column($tree[0]['children'], 'element'), 'parentId'))->toBe(array_fill(0, 8, $parent->id));
    expect($large['queries'])->toBeLessThanOrEqual($small['queries']);
});

it('keeps template cache tags for tree() linked structure entries', function() {
    $section = F::entrySection();
    $section->type = \craft\models\Section::TYPE_STRUCTURE;
    expect(Craft::$app->getEntries()->saveSection($section))->toBeTrue();
    $section = Craft::$app->getEntries()->getSectionById($section->id);
    [$parent, $child] = F::entries(2, $section);
    expect(Craft::$app->getStructures()->append($section->structureId, $child, $parent))->toBeTrue();
    $menu = F::menu();
    F::entryNode($menu, $child);
    $variable = new NavigationVariable();
    $variable->tree($menu->handle, ['withLinkedElements' => true]);

    $elements = Craft::$app->getElements();
    $elements->startCollectingCacheInfo();
    $variable->tree($menu->handle, ['withLinkedElements' => true]);
    [$dependency] = $elements->stopCollectingCacheInfo();

    // A {% cache %} around the tree clears when any entry is saved, as the per-entry parent lookups made it do.
    expect($dependency->tags)->toContain('element::' . craft\elements\Entry::class . '::*');
});

it('serializes authors of linked entries under a filtered tree() and clears its template cache when they change', function() {
    $elements = Craft::$app->getElements();
    $section = F::entrySection();
    $section->type = \craft\models\Section::TYPE_STRUCTURE;
    expect(Craft::$app->getEntries()->saveSection($section))->toBeTrue();
    $section = Craft::$app->getEntries()->getSectionById($section->id);

    $users = [];

    foreach (range(1, 3) as $i) {
        $user = new User(['username' => uniqid('author'), 'email' => uniqid('author') . '@example.test']);
        expect($elements->saveElement($user))->toBeTrue();
        $users[] = $user;
    }

    $entries = F::entries(4, $section);
    $parent = array_shift($entries);
    $menu = F::menu();
    $root = F::customNode($menu, 'Root', '/root');

    // Two entries have two authors out of ID order, one has none.
    foreach ($entries as $i => $entry) {
        expect(Craft::$app->getStructures()->append($section->structureId, $entry, $parent))->toBeTrue();
        $entry = Entry::find()->id($entry->id)->status(null)->one();
        $entry->setAuthorIds([[$users[1]->id, $users[0]->id], [$users[2]->id, $users[0]->id], []][$i]);
        // The fixture entry type allows one author, so skip validation to store several.
        expect($elements->saveElement($entry, false))->toBeTrue();
        F::entryNode($menu, $entry, $root);
    }

    $variable = new NavigationVariable();
    $read = fn() => $variable->tree(['handle' => $menu->handle, 'level' => 1], ['withLinkedElements' => true]);
    $authors = fn(array $tree) => array_map(fn(array $child) => $child['element']['authorIds'], $tree[0]['children']);
    $expected = fn() => array_map(fn($entry) => Entry::find()->id($entry->id)->status(null)->one()->getAuthorIds(), $entries);
    $collect = function() use ($elements, $read) {
        $elements->startCollectingCacheInfo();
        $read();
        [$dependency] = $elements->stopCollectingCacheInfo();
        $dependency->evaluateDependency(Craft::$app->getCache());

        return $dependency;
    };

    $read();
    expect($authors($read()))->toBe($expected())
        ->and($authors($read())[0])->toBe([$users[1]->id, $users[0]->id]);

    // Removing a co-author changes the serialized authors, so a {% cache %} around the tree must clear.
    $dependency = $collect();
    expect($elements->deleteElement($users[0]))->toBeTrue()
        ->and($dependency->isChanged(Craft::$app->getCache()))->toBeTrue()
        ->and($authors($read()))->toBe($expected());

    $dependency = $collect();
    expect($elements->restoreElement(User::find()->id($users[0]->id)->trashed()->status(null)->one()))->toBeTrue()
        ->and($dependency->isChanged(Craft::$app->getCache()))->toBeTrue()
        ->and($authors($read()))->toBe($expected());
});
