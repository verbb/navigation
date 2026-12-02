<?php

declare(strict_types=1);

use Tests\Support\Fixtures\NavigationFixtureFactory as F;
use Tests\Support\Performance\QueryProfiler;
use Tests\Support\WebRequestSimulator as W;
use verbb\navigation\elements\Node;

it('loads linked elements of eager-loaded children in one batch', function() {
    $menu = F::menu();
    $parents = [F::customNode($menu, 'First', '/first'), F::customNode($menu, 'Second', '/second')];
    $entries = F::entries(6);

    foreach ($entries as $i => $entry) {
        F::entryNode($menu, $entry, $parents[$i % 2]);
    }

    W::withAbsoluteUrl(Craft::$app->getSites()->getPrimarySite()->getBaseUrl(), function() use ($menu, $entries) {
        // Without hierarchy wiring, Craft eager-loads the children itself, as GraphQL does without a menu handle.
        $roots = Node::find()->menuId($menu->id)->level(1)->withNodeHierarchy(false)->with(['children'])->all();
        $children = array_merge(...array_map(fn(Node $root) => $root->getChildren()->all(), $roots));

        expect($children)->toHaveCount(6);

        $urls = [];
        $profile = QueryProfiler::profile(function() use ($children, &$urls) {
            return $urls = array_map(fn(Node $child) => $child->getUrl(), $children);
        });

        expect($profile['queries'])->toBe(1);
        expect($urls)->toEqualCanonicalizing(array_map(fn($entry) => $entry->getUrl(), $entries));
    });
});

it('keeps children wired from a query result in that query’s batch', function() {
    $menu = F::menu();
    $parent = F::customNode($menu, 'Parent', '/parent');

    foreach (F::entries(3) as $entry) {
        F::entryNode($menu, $entry, $parent);
    }

    W::withAbsoluteUrl(Craft::$app->getSites()->getPrimarySite()->getBaseUrl(), function() use ($menu) {
        $nodes = Node::find()->menuId($menu->id)->withNodeHierarchy(true)->all();
        $profile = QueryProfiler::profile(fn() => array_map(fn(Node $node) => $node->getUrl(), $nodes));

        expect($profile['queries'])->toBe(1);
    });
});

it('batches aliased eager-loaded children too', function() {
    $menu = F::menu();
    $parent = F::customNode($menu, 'Parent', '/parent');

    foreach (F::entries(4) as $entry) {
        F::entryNode($menu, $entry, $parent);
    }

    W::withAbsoluteUrl(Craft::$app->getSites()->getPrimarySite()->getBaseUrl(), function() use ($menu) {
        $root = Node::find()->menuId($menu->id)->level(1)->withNodeHierarchy(false)->with(['children as subnav'])->one();
        $children = $root->getEagerLoadedElements('subnav')->all();

        expect($children)->toHaveCount(4);

        $profile = QueryProfiler::profile(fn() => array_map(fn(Node $child) => $child->getUrl(), $children));
        expect($profile['queries'])->toBe(1);
    });
});
