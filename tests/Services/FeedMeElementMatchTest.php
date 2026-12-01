<?php

declare(strict_types=1);

use craft\elements\Entry;
use craft\feedme\models\FeedModel;
use Tests\Support\Fixtures\NavigationFixtureFactory as F;
use verbb\navigation\integrations\NodeFeedMeElement;
use verbb\navigation\nodetypes\Category as CategoryNodeType;
use verbb\navigation\nodetypes\Entry as EntryNodeType;

// Feed Me isn't part of the test app's dependencies. Install `craftcms/feed-me` into the
// generated app to run these; they don't need the Feed Me plugin to be installed in Craft.
function feedMeElementMatch(array $menuIds, array $fieldMapping, array $feedData): ?int
{
    $service = new NodeFeedMeElement();
    $service->feed = new FeedModel(['fieldMapping' => $fieldMapping]);
    $service->setModel(['elementGroup' => [verbb\navigation\elements\Node::class => $menuIds[0]], 'siteId' => null]);

    $value = $service->parseAttribute($feedData, 'elementId', $fieldMapping['elementId']);

    return $value === null ? null : (int)$value;
}

function feedMeElementMapping(string $match, ?string $type): array
{
    $mapping = [
        'title' => ['attribute' => true, 'node' => 'title', 'default' => ''],
        'elementId' => ['attribute' => true, 'node' => 'link', 'default' => '', 'options' => ['match' => $match]],
    ];

    if ($type !== null) {
        $mapping['type'] = ['attribute' => true, 'node' => 'usedefault', 'default' => $type];
    }

    return $mapping;
}

beforeEach(function() {
    if (!class_exists(FeedModel::class)) {
        $this->markTestSkipped('Feed Me is not installed in the test app.');
    }
});

it('matches only elements of the node type’s element class', function(string $match) {
    $menu = F::menu();
    $suffix = uniqid();
    // The category exists first, so it has the lower element ID and the earlier site row.
    $category = F::categories(1, F::categoryGroup())[0];
    $category->title = "Shared {$suffix}";
    $category->slug = "shared-{$suffix}";
    expect(Craft::$app->getElements()->saveElement($category))->toBeTrue();
    $entry = F::entries(1, F::entrySection())[0];
    $entry->title = "Shared {$suffix}";
    $entry->slug = "shared-{$suffix}";
    expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();

    $value = $match === 'slug' ? "shared-{$suffix}" : "Shared {$suffix}";

    expect(feedMeElementMatch([$menu->id], feedMeElementMapping($match, EntryNodeType::class), ['link' => $value]))->toBe($entry->id)
        ->and(feedMeElementMatch([$menu->id], feedMeElementMapping($match, CategoryNodeType::class), ['link' => $value]))->toBe($category->id)
        // A feed without a mapped type still matches any element type, as it always has.
        ->and(feedMeElementMatch([$menu->id], feedMeElementMapping($match, null), ['link' => $value]))->toBe($category->id);
})->with(['slug', 'title']);

it('never matches a draft or revision of another element', function() {
    $menu = F::menu();
    $suffix = uniqid();
    $section = F::entrySection();
    $old = F::entries(1, $section)[0];

    // The old entry's revision keeps the slug after it's renamed, and a new entry then takes it.
    $old->slug = "moved-{$suffix}";
    expect(Craft::$app->getElements()->saveElement($old))->toBeTrue();
    Craft::$app->getRevisions()->createRevision($old);
    $old->slug = "renamed-{$suffix}";
    expect(Craft::$app->getElements()->saveElement($old))->toBeTrue();
    Craft::$app->getRevisions()->createRevision($old);
    $new = F::entries(1, $section)[0];
    $new->slug = "moved-{$suffix}";
    expect(Craft::$app->getElements()->saveElement($new))->toBeTrue();

    $revisionIds = Entry::find()->revisionOf($old->id)->slug("moved-{$suffix}")->status(null)->ids();

    expect($revisionIds)->not->toBe([])
        ->and(feedMeElementMatch([$menu->id], feedMeElementMapping('slug', EntryNodeType::class), ['link' => "moved-{$suffix}"]))->toBe($new->id)
        ->and(feedMeElementMatch([$menu->id], feedMeElementMapping('slug', null), ['link' => "moved-{$suffix}"]))->toBe($new->id);
});
