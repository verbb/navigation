<?php

declare(strict_types=1);

use Tests\Support\Fixtures\PluginMigrationFixture as Source;
use verbb\navigation\Navigation;
use verbb\navigation\elements\Node;
use verbb\navigation\migrations\plugins\MigrateFromTkaNavigation;

// tka's editor starts each node with a blank label ("Leave blank to use Entry Title") and anchor.
function migrateTkaTree(array $f, array $tree): array
{
    $blank = ['entryId' => null, 'customLabel' => '', 'url' => '', 'anchor' => '', 'newTab' => false, 'cssClass' => '', 'children' => []];
    $tree = array_map(static fn(array $node): array => array_merge($blank, $node), $tree);
    Craft::$app->getDb()->createCommand()->update('{{%tka_navigations_sites}}', ['nodes' => json_encode($tree)], ['siteId' => $f['primary']->id])->execute();

    $result = Navigation::$plugin->createMigrator(MigrateFromTkaNavigation::class, ['handle' => $f['handle']])->run();
    expect($result->ok)->toBeTrue(json_encode($result->lines));

    $menu = Navigation::$plugin->getMenus()->getMenuByHandle($f['handle']);

    return Node::find()->menuId($menu->id)->siteId($f['primary']->id)->status(null)->all();
}

it('migrates blank tka labels as the entry title and keeps them in sync', function() {
    Source::with('tka-navigation', function($f) {
        $linked = $f['linked'];
        $nodes = migrateTkaTree($f, [
            ['type' => 'entry', 'entryId' => $linked->id],
            ['type' => 'anchor', 'entryId' => $linked->id, 'anchor' => 'team'],
            ['type' => 'entry', 'entryId' => $linked->id, 'customLabel' => 'Custom label'],
            ['type' => 'url', 'url' => '/no-label'],
        ]);
        $entry = craft\elements\Entry::find()->id($linked->id)->siteId($f['primary']->id)->status(null)->one();

        expect($entry->title)->not->toBeEmpty()
            ->and($nodes)->toHaveCount(4)
            ->and($nodes[0]->title)->toBe($entry->title)
            ->and($nodes[0]->hasOverriddenTitle())->toBeFalse()
            ->and($nodes[1]->title)->toBe($entry->title)
            ->and($nodes[1]->urlSuffix)->toBe('#team')
            ->and($nodes[2]->title)->toBe('Custom label')
            // A blank label with no entry keeps the placeholder title.
            ->and($nodes[3]->title)->toBe('Untitled');

        // Renaming the entry renames nodes that use its title, but not a custom label.
        $entry->title = 'Renamed linked entry';
        expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();

        $renamed = Node::find()->id(array_map(static fn(Node $node): int => $node->id, $nodes))->siteId($f['primary']->id)->status(null)->all();
        expect($renamed[0]->title)->toBe('Renamed linked entry')
            ->and($renamed[1]->title)->toBe('Renamed linked entry')
            ->and($renamed[2]->title)->toBe('Custom label');
    });
});

it('treats whitespace-only tka labels as blank', function() {
    Source::with('tka-navigation', function($f) {
        $linked = $f['linked'];
        // A whitespace-only title would fail validation and drop the node with its children.
        $nodes = migrateTkaTree($f, [
            ['type' => 'entry', 'entryId' => $linked->id, 'customLabel' => '  ', 'children' => [
                ['type' => 'url', 'url' => '/child', 'customLabel' => 'Child'],
            ]],
            ['type' => 'url', 'url' => '/spaces', 'customLabel' => " \t "],
        ]);
        $entry = craft\elements\Entry::find()->id($linked->id)->siteId($f['primary']->id)->status(null)->one();

        expect($nodes)->toHaveCount(3)
            ->and($nodes[0]->title)->toBe($entry->title)
            ->and($nodes[0]->hasOverriddenTitle())->toBeFalse()
            ->and($nodes[1]->title)->toBe('Child')
            ->and($nodes[1]->getParent()?->id)->toBe($nodes[0]->id)
            ->and($nodes[2]->title)->toBe('Untitled');
    });
});

it('migrates tka anchor links without an entry as the fragment alone', function() {
    Source::with('tka-navigation', function($f) {
        $nodes = migrateTkaTree($f, [
            ['type' => 'anchor', 'customLabel' => 'Anchor only', 'anchor' => 'contact-form'],
            ['type' => 'anchor', 'customLabel' => 'Hash anchor', 'anchor' => '#team'],
        ]);

        expect($nodes)->toHaveCount(2)
            ->and($nodes[0]->getUrl())->toBe('#contact-form')
            ->and($nodes[0]->urlSuffix)->toBeEmpty()
            ->and((string)$nodes[0]->getLink())->toContain('href="#contact-form"')
            ->and($nodes[1]->getUrl())->toBe('#team');
    });
});
