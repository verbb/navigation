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
