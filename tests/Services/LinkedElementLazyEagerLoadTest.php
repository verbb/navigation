<?php

declare(strict_types=1);

use craft\elements\Entry;
use craft\elements\User;
use Tests\Support\Fixtures\NavigationFixtureFactory as F;
use Tests\Support\Performance\QueryProfiler;
use verbb\navigation\elements\Node;

it('lets lazily loaded linked entries batch their authors', function() {
    $elements = Craft::$app->getElements();
    $users = [];

    foreach (range(1, 2) as $i) {
        $user = new User(['username' => uniqid('author'), 'email' => uniqid('author') . '@example.test']);
        expect($elements->saveElement($user))->toBeTrue();
        $users[] = $user;
    }

    $menu = F::menu();
    $expected = [];

    $link = function(int $count) use ($elements, $users, $menu, &$expected) {
        foreach (F::entries($count) as $i => $entry) {
            $entry = Entry::find()->id($entry->id)->status(null)->one();
            $entry->setAuthorIds([$users[$i % 2]->id]);
            expect($elements->saveElement($entry, false))->toBeTrue();
            F::entryNode($menu, $entry);
            $expected[] = [$users[$i % 2]->id];
        }
    };

    // Read authors the way a template does, through each node's lazily loaded linked element.
    $read = fn() => array_map(
        fn(Node $node) => array_map(fn(User $user) => $user->id, $node->getElement()->getAuthors()),
        Node::find()->menuId($menu->id)->all(),
    );

    $link(2);
    $read();
    $small = QueryProfiler::profile($read);
    $link(6);
    $read();

    $authors = null;
    $large = QueryProfiler::profile(function() use ($read, &$authors) {
        return $authors = $read();
    });

    expect($authors)->toBe($expected);
    expect($large['queries'])->toBeLessThanOrEqual($small['queries']);
});

it('keeps duplicate links as separate instances in the shared query result', function() {
    $menu = F::menu();
    [$first, $second] = F::entries(2);
    F::entryNode($menu, $first);
    F::entryNode($menu, $first);
    F::entryNode($menu, $second);

    $nodes = Node::find()->menuId($menu->id)->all();
    $linked = array_map(fn(Node $node) => $node->getElement(), $nodes);

    expect($linked[0])->not->toBe($linked[1])
        ->and($linked[0]->id)->toBe($linked[1]->id);

    foreach ($linked as $element) {
        expect($element->elementQueryResult)->toHaveCount(3);

        foreach ($linked as $index => $other) {
            expect($element->elementQueryResult[$index])->toBe($other);
        }
    }
});
