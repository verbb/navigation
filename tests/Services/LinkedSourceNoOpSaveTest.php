<?php

declare(strict_types=1);

use craft\elements\Entry;
use craft\events\ModelEvent;
use Tests\Support\Fixtures\NavigationFixtureFactory as F;
use Tests\Support\WebRequestSimulator as W;
use verbb\navigation\elements\Node;
use verbb\navigation\events\NavigationCacheInvalidationEvent;
use verbb\navigation\Navigation;
use verbb\navigation\services\NavigationCache;
use yii\base\Event;

/**
 * Saves $entry and returns the IDs of nodes saved and the menu cache invalidations fired meanwhile.
 */
function linkedSourceSaveEffects(Entry $entry): array
{
    $savedNodeIds = [];
    $invalidations = [];
    $onNodeSave = function(ModelEvent $event) use (&$savedNodeIds) {
        $savedNodeIds[] = $event->sender->id;
    };
    $onInvalidate = function(NavigationCacheInvalidationEvent $event) use (&$invalidations) {
        $invalidations[] = $event->tags;
    };

    Event::on(Node::class, Node::EVENT_AFTER_SAVE, $onNodeSave);
    Navigation::$plugin->getNavigationCache()->on(NavigationCache::EVENT_INVALIDATE, $onInvalidate);

    try {
        expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();
    } finally {
        Event::off(Node::class, Node::EVENT_AFTER_SAVE, $onNodeSave);
        Navigation::$plugin->getNavigationCache()->off(NavigationCache::EVENT_INVALIDATE, $onInvalidate);
    }

    return [$savedNodeIds, $invalidations];
}

function linkedSourceMenuTags(string $menuUid): array
{
    return [Navigation::$plugin->getNavigationCache()->menuTag($menuUid)];
}

it('leaves linked nodes and their menu cache alone when a save changes nothing they store', function() {
    $menu = F::menu();
    $entry = F::entries(1)[0];
    $node = F::entryNode($menu, $entry);

    // The first save stores the entry's URI on the node. Later saves have nothing to change.
    linkedSourceSaveEffects(Entry::find()->id($entry->id)->one());
    $dateUpdated = Node::find()->id($node->id)->status(null)->one()->dateUpdated;

    W::withAbsoluteUrl('https://linked-noop.invalid/', fn() => Node::find()->menuId($menu->id)->all());

    [$saved, $invalidations] = linkedSourceSaveEffects(Entry::find()->id($entry->id)->one());

    expect($saved)->toBe([]);

    foreach ($invalidations as $tags) {
        expect(array_intersect($tags, linkedSourceMenuTags($menu->uid)))->toBe([]);
    }

    expect(Node::find()->id($node->id)->status(null)->one()->dateUpdated)->toEqual($dateUpdated);

    $cached = W::withAbsoluteUrl('https://linked-noop.invalid/', fn() => Navigation::$plugin->getNavigationCache()->getCachedNodes(Node::find()->menuId($menu->id)));
    expect($cached)->not->toBeNull();
});

it('still syncs and clears the menu when the title, URI or status changes', function(string $change) {
    $menu = F::menu();
    $entry = F::entries(1)[0];
    $node = F::entryNode($menu, $entry);
    linkedSourceSaveEffects(Entry::find()->id($entry->id)->one());

    $entry = Entry::find()->id($entry->id)->status(null)->one();

    match ($change) {
        'title' => $entry->title = 'Renamed link',
        'slug' => $entry->slug = 'renamed-link',
        'status' => $entry->enabled = false,
    };

    [$saved, $invalidations] = linkedSourceSaveEffects($entry);

    expect($saved)->toContain($node->id);
    expect(array_merge(...$invalidations))->toContain(Navigation::$plugin->getNavigationCache()->menuTag($menu->uid));

    $after = Node::find()->id($node->id)->status(null)->one();

    match ($change) {
        'title' => expect($after->title)->toBe('Renamed link'),
        'slug' => expect($after->getRawUrl())->toBe($entry->uri),
        'status' => expect($after->enabled && $after->getEnabledForSite())->toBeFalse(),
    };
})->with(['title', 'slug', 'status']);

it('does not re-save a node whose title is overridden when only the source title changes', function() {
    $menu = F::menu();
    $entry = F::entries(1)[0];
    $node = F::entryNode($menu, $entry);
    $node = Node::find()->id($node->id)->status(null)->one();
    $node->title = 'Custom label';
    expect(Craft::$app->getElements()->saveElement($node))->toBeTrue();
    expect(Node::find()->id($node->id)->status(null)->one()->hasOverriddenTitle())->toBeTrue();

    linkedSourceSaveEffects(Entry::find()->id($entry->id)->one());
    $entry = Entry::find()->id($entry->id)->one();
    $entry->title = 'Source renamed';

    [$saved] = linkedSourceSaveEffects($entry);

    expect($saved)->toBe([]);
    expect(Node::find()->id($node->id)->status(null)->one()->title)->toBe('Custom label');
});
