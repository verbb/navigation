<?php

use Tests\Support\Fixtures\NavigationFixtureFactory as F;
use verbb\navigation\elements\db\NodeQuery;
use verbb\navigation\elements\Node;

$prepare = function(NodeQuery $query): string {
    return $query->createCommand()->getRawSql();
};

$scopedTo = fn(int $structureId) => "`structureelements`.`structureId`=$structureId";

it('scopes handle and menu ID queries to the menu structure', function() use ($prepare, $scopedTo) {
    $menu = F::menu();
    $other = F::menu();
    $node = F::customNode($menu, 'Node', '/node');
    F::customNode($other, 'Other', '/other');

    foreach ([
        Node::find()->handle($menu->handle),
        Node::find()->menuId($menu->id),
        Node::find()->menuId((string)$menu->id),
    ] as $query) {
        expect($prepare($query))->toContain($scopedTo($menu->structureId));
        expect($query->status(null)->ids())->toBe([$node->id]);
    }
});

it('returns the same nodes as an unscoped query', function() {
    $menu = F::menu();
    $other = F::menu();
    $parent = F::customNode($menu, 'Parent', '/parent');
    F::customNode($menu, 'Child', '/child', $parent);
    F::customNode($other, 'Other', '/other');

    foreach ([null, 1, 2] as $level) {
        $scoped = Node::find()->handle($menu->handle)->level($level)->status(null)->ids();
        $unscoped = Node::find()->handle([$menu->handle])->level($level)->status(null)->ids();

        expect($scoped)->toBe($unscoped);
    }
});

it('rescopes a query that is reused for another menu', function() use ($prepare, $scopedTo) {
    $menu = F::menu();
    $other = F::menu();
    F::customNode($menu, 'Node', '/node');
    $otherNode = F::customNode($other, 'Other', '/other');

    $query = Node::find()->handle($menu->handle)->status(null);
    $query->ids();
    $query->handle($other->handle);

    expect($prepare($query))->toContain($scopedTo($other->structureId));

    $nodes = $query->all();
    expect(array_map(fn($node) => $node->id, $nodes))->toBe([$otherNode->id]);
    expect((int)$nodes[0]->structureId)->toBe((int)$other->structureId);
    expect((int)$nodes[0]->level)->toBe(1);

    $query->handle(['*']);
    $prepare($query);
    expect($query->structureId)->toBeNull();
});

it('keeps a structure ID set after a resolved one', function() use ($prepare, $scopedTo) {
    $menu = F::menu();
    $other = F::menu();

    $query = Node::find()->handle($menu->handle);
    $prepare($query);
    $query->structureId($other->structureId);

    expect($prepare($query))->toContain($scopedTo($other->structureId));
});

it('leaves wildcard, multiple and negated selectors unscoped', function() use ($prepare) {
    $menu = F::menu();

    foreach ([
        Node::find()->handle('*'),
        Node::find()->handle([$menu->handle]),
        Node::find()->handle('not ' . $menu->handle),
        Node::find()->menuId([$menu->id]),
    ] as $query) {
        $prepare($query);
        expect($query->structureId)->toBeNull();
    }
});

it('respects an explicit structure setting', function() use ($prepare) {
    $menu = F::menu();

    $query = Node::find()->handle($menu->handle)->withStructure(false);
    $prepare($query);
    expect($query->structureId)->toBeNull();

    $query = Node::find()->handle($menu->handle);
    $query->structureId = false;
    $prepare($query);
    expect($query->structureId)->toBeFalse();
});

it('limits the structure join to menu structures when no single menu is set', function() use ($prepare) {
    $menu = F::menu();
    $other = F::menu();
    $parent = F::customNode($menu, 'Parent', '/parent');
    $child = F::customNode($menu, 'Child', '/child', $parent);
    $otherNode = F::customNode($other, 'Other', '/other');
    $entry = F::entries(1)[0];
    $linked = F::entryNode($other, $entry);
    $menuScope = '`structureelements`.`structureId` = `navigation_menus`.`structureId`';

    foreach ([
        Node::find()->handle([$menu->handle, $other->handle]),
        Node::find()->menuId([$menu->id, $other->id]),
        Node::find()->level(1),
        Node::find()->elementId($entry->id),
    ] as $query) {
        expect($prepare($query))->toContain($menuScope);
    }

    // A single menu still uses its own structure ID rather than the menu join.
    expect($prepare(Node::find()->handle($menu->handle)))->not->toContain($menuScope);

    $nodes = Node::find()->handle([$menu->handle, $other->handle])->status(null)->all();
    $byId = [];

    foreach ($nodes as $node) {
        $byId[$node->id] = $node;
    }

    expect(array_keys($byId))->toEqualCanonicalizing([$parent->id, $child->id, $otherNode->id, $linked->id]);
    expect((int)$byId[$child->id]->level)->toBe(2);
    expect((int)$byId[$child->id]->structureId)->toBe((int)$menu->structureId);
    expect((int)$byId[$otherNode->id]->structureId)->toBe((int)$other->structureId);

    $roots = Node::find()->handle([$menu->handle, $other->handle])->level(1)->status(null)->ids();
    expect($roots)->toEqualCanonicalizing([$parent->id, $otherNode->id, $linked->id]);

    $found = Node::find()->elementId($entry->id)->status(null)->one();
    expect($found?->id)->toBe($linked->id);
    expect((int)$found->lft)->toBeGreaterThan(0);
});
