<?php

use craft\elements\Entry;
use craft\models\Section;
use Tests\Support\Fixtures\NavigationFixtureFactory as F;
use Tests\Support\WebRequestSimulator as W;
use verbb\navigation\elements\Node;
use verbb\navigation\events\NavigationCacheInvalidationEvent;
use verbb\navigation\Navigation;
use verbb\navigation\services\NavigationCache;
use yii\base\Event;

/**
 * A structure section whose child URIs include the parent's URI, with a menu linking the child.
 */
function linkedDescendantUriFixture(): array
{
    $section = F::entrySection();
    $section->type = Section::TYPE_STRUCTURE;
    $section->maxLevels = 3;

    foreach ($section->getSiteSettings() as $siteSettings) {
        $siteSettings->uriFormat = "{parent.uri ?? '{$section->handle}'}/{slug}";
    }

    expect(Craft::$app->getEntries()->saveSection($section))->toBeTrue();
    $section = Craft::$app->getEntries()->getSectionById($section->id);

    [$parent, $child, $other] = F::entries(3, $section);
    expect(Craft::$app->getStructures()->append($section->structureId, $child, $parent))->toBeTrue();
    $child = Entry::find()->id($child->id)->one();
    expect(Craft::$app->getElements()->saveElement($child))->toBeTrue();
    expect($child->uri)->toBe($parent->uri . '/' . $child->slug);

    $menu = F::menu();
    $node = F::entryNode($menu, $child);
    $otherMenu = F::menu();
    F::entryNode($otherMenu, $other);

    return [$parent, $child, $menu, $node, $otherMenu];
}

function linkedDescendantUriRead(int $menuId): array
{
    return W::withAbsoluteUrl('https://descendant-uri.invalid/', function() use ($menuId) {
        $query = Node::find()->menuId($menuId)->withNodeHierarchy(false);
        $nodes = $query->all();
        $cached = Navigation::$plugin->getNavigationCache()->getCachedNodes(
            Node::find()->menuId($menuId)->withNodeHierarchy(false),
        );

        return [$nodes, $cached !== null];
    });
}

it('refreshes a cached menu when a parent entry slug change moves a linked child', function() {
    [$parent, $child, $menu, $node] = linkedDescendantUriFixture();

    [$warm, $isCached] = linkedDescendantUriRead($menu->id);
    expect($isCached)->toBeTrue();
    expect($warm[0]->getRawElementUrl())->toBe($child->uri);

    // Craft's queued job does this for the parent's descendants after the slug change.
    $parent->slug .= '-renamed';
    expect(Craft::$app->getElements()->saveElement($parent))->toBeTrue();
    Craft::$app->getElements()->updateDescendantSlugsAndUris($parent, true, false);

    $newUri = Entry::find()->id($child->id)->one()->uri;
    expect($newUri)->toContain('-renamed/');

    [$nodes] = linkedDescendantUriRead($menu->id);
    expect($nodes[0]->id)->toBe($node->id);
    expect($nodes[0]->getRawElementUrl())->toBe($newUri);
});

it('invalidates only menus linking the moved entries', function() {
    [$parent, , $menu, , $otherMenu] = linkedDescendantUriFixture();
    linkedDescendantUriRead($menu->id);
    [, $otherCached] = linkedDescendantUriRead($otherMenu->id);
    expect($otherCached)->toBeTrue();

    $menuUid = Navigation::$plugin->getMenus()->getMenuById($menu->id)->uid;
    $events = [];
    $listener = static function(NavigationCacheInvalidationEvent $event) use (&$events) {
        $events[] = $event;
    };
    Event::on(NavigationCache::class, NavigationCache::EVENT_INVALIDATE, $listener);

    // Reload the parent so its structure position includes the child.
    $parent = Entry::find()->id($parent->id)->one();

    try {
        $parent->slug .= '-moved';
        Craft::$app->getElements()->updateElementSlugAndUri($parent, true, true, false);
    } finally {
        Event::off(NavigationCache::class, NavigationCache::EVENT_INVALIDATE, $listener);
    }

    // One event for each site the moved child is linked on.
    $menuEvents = array_values(array_filter($events, static fn($event) => $event->menuUid === $menuUid));
    expect($menuEvents)->not->toBe([]);
    expect(array_unique(array_map(static fn($event) => $event->siteId, $menuEvents)))->toHaveCount(count($menuEvents));

    [, $otherStillCached] = linkedDescendantUriRead($otherMenu->id);
    expect($otherStillCached)->toBeTrue();
});

it('leaves cached menus alone when a structure update does not change a linked URI', function() {
    [$parent, , $menu] = linkedDescendantUriFixture();
    [, $isCached] = linkedDescendantUriRead($menu->id);
    expect($isCached)->toBeTrue();

    $events = [];
    $listener = static function(NavigationCacheInvalidationEvent $event) use (&$events) {
        $events[] = $event;
    };
    Event::on(NavigationCache::class, NavigationCache::EVENT_INVALIDATE, $listener);

    try {
        // Craft runs this for a structure entry's children whenever the entry is saved.
        Craft::$app->getElements()->updateDescendantSlugsAndUris(Entry::find()->id($parent->id)->one(), true, false);
    } finally {
        Event::off(NavigationCache::class, NavigationCache::EVENT_INVALIDATE, $listener);
    }

    expect($events)->toBe([]);
    [, $stillCached] = linkedDescendantUriRead($menu->id);
    expect($stillCached)->toBeTrue();
});
