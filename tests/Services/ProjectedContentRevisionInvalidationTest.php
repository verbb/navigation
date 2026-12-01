<?php

use Tests\Support\Fixtures\NavigationFixtureFactory as F;
use verbb\navigation\events\NavigationCacheInvalidationEvent;
use verbb\navigation\Navigation;
use verbb\navigation\services\NavigationCache;
use yii\base\Event;

function projectedContentInvalidations(callable $callback): array
{
    $events = [];
    $listener = static function(NavigationCacheInvalidationEvent $event) use (&$events) {
        $events[] = $event->tags;
    };
    Event::on(NavigationCache::class, NavigationCache::EVENT_INVALIDATE, $listener);

    try {
        $callback();
    } finally {
        Event::off(NavigationCache::class, NavigationCache::EVENT_INVALIDATE, $listener);
    }

    return $events;
}

it('does not invalidate a Dynamic source when a revision of its entry is saved', function() {
    $section = F::entrySection();
    $menu = F::menu();
    F::dynamicSectionNode($menu, $section);
    $entry = F::entries(1, $section)[0];
    $tag = Navigation::$plugin->getNavigationCache()->sectionTag($section->uid);
    $hasTag = static fn(array $tags) => in_array($tag, $tags, true);

    $revisionEvents = projectedContentInvalidations(function() use ($entry) {
        // Force a new revision even if the entry is unchanged since its last one.
        expect(Craft::$app->getRevisions()->createRevision($entry, null, null, [], true))->toBeInt();
    });
    expect(array_filter($revisionEvents, $hasTag))->toBe([]);

    // Saving the entry itself still refreshes menus listing that section.
    $entry->title = 'Renamed for projection';
    $saveEvents = projectedContentInvalidations(function() use ($entry) {
        expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();
    });
    expect(array_filter($saveEvents, $hasTag))->not->toBe([]);
});
