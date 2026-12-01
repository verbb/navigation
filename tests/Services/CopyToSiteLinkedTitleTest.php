<?php

use craft\elements\Entry;
use Tests\Support\Fixtures\NavigationFixtureFactory as F;
use verbb\navigation\elements\Node;
use verbb\navigation\models\MenuSettings;
use verbb\navigation\Navigation;

function copyToSiteLinkedTitleFixture(): array
{
    $secondary = F::secondarySite();
    $primary = Craft::$app->getSites()->getPrimarySite();
    $menu = F::menu(null, MenuSettings::PROPAGATION_METHOD_NONE);
    $entry = F::entries(1, F::entrySection())[0];
    $entry->title = 'Hello';
    expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();
    $localized = Entry::find()->id($entry->id)->siteId($secondary->id)->status(null)->one();
    expect($localized)->not->toBeNull();
    $localized->title = 'Bonjour';
    expect(Craft::$app->getElements()->saveElement($localized))->toBeTrue();

    return [$primary, $secondary, $menu, $entry];
}

function copyToSiteLinkedTitleCopy(MenuSettings $menu, int $sourceSiteId, Node $node, int $targetSiteId, bool $remap): Node
{
    $result = Navigation::$plugin->getNodes()->copyNodesToSite($menu->id, $sourceSiteId, [$node->id], $targetSiteId, false, $remap);
    expect($result['successCount'])->toBe(1);

    return Node::find()->id($result['copiedNodeIds'][0])->siteId($targetSiteId)->status(null)->one();
}

it('copies a remapped linked node with the target site element title', function() {
    [$primary, $secondary, $menu, $entry] = copyToSiteLinkedTitleFixture();
    $node = F::entryNode($menu, $entry);
    expect($node->title)->toBe('Hello');

    $copy = copyToSiteLinkedTitleCopy($menu, $primary->id, $node, $secondary->id, true);

    expect($copy->getElementSiteId())->toBe($secondary->id);
    expect($copy->title)->toBe('Bonjour');
    expect($copy->hasOverriddenTitle())->toBeFalse();

    // The copy keeps following its target-site element, like a node added on that site.
    $localized = Entry::find()->id($entry->id)->siteId($secondary->id)->status(null)->one();
    $localized->title = 'Bonjour renamed';
    expect(Craft::$app->getElements()->saveElement($localized))->toBeTrue();
    $copy = Node::find()->id($copy->id)->siteId($secondary->id)->status(null)->one();
    expect($copy->title)->toBe('Bonjour renamed');
});

it('keeps authored and unremapped titles when copying a linked node to another site', function() {
    [$primary, $secondary, $menu, $entry] = copyToSiteLinkedTitleFixture();
    $authored = F::entryNode($menu, $entry);
    $authored->title = 'Authored label';
    expect(Craft::$app->getElements()->saveElement($authored))->toBeTrue();
    $mirrored = F::entryNode($menu, $entry);

    $authoredCopy = copyToSiteLinkedTitleCopy($menu, $primary->id, $authored, $secondary->id, true);
    expect($authoredCopy->getElementSiteId())->toBe($secondary->id);
    expect($authoredCopy->title)->toBe('Authored label');

    // Without remapping the copy still links to the source-site element, so its title still mirrors it.
    $sourceLinkedCopy = copyToSiteLinkedTitleCopy($menu, $primary->id, $mirrored, $secondary->id, false);
    expect($sourceLinkedCopy->getElementSiteId())->toBe($primary->id);
    expect($sourceLinkedCopy->title)->toBe('Hello');
    expect($sourceLinkedCopy->hasOverriddenTitle())->toBeFalse();
});

it('mirrors the target site title when the source has no stored linked site', function() {
    [$primary, $secondary, $menu, $entry] = copyToSiteLinkedTitleFixture();
    $node = F::entryNode($menu, $entry);
    $settings = Navigation::$plugin->getNodeSites()->getSettings($node->id, $primary->id);
    $settings->linkedElementSiteId = null;
    expect(Navigation::$plugin->getNodeSites()->saveSettings($settings))->toBeTrue();
    $node = Node::find()->id($node->id)->siteId($primary->id)->status(null)->one();
    expect($node->getElementSiteId())->toBe($primary->id);

    // Without a stored linked site the copy links to its own site's element.
    $copy = copyToSiteLinkedTitleCopy($menu, $primary->id, $node, $secondary->id, false);

    expect($copy->getElementSiteId())->toBe($secondary->id);
    expect($copy->title)->toBe('Bonjour');
    expect($copy->hasOverriddenTitle())->toBeFalse();
});

it('keeps the source title when the target site has no element to remap to', function() {
    [$primary, $secondary, $menu, $entry] = copyToSiteLinkedTitleFixture();
    $node = F::entryNode($menu, $entry);
    // Drop the entry from the target site. Only sections that let entries choose their sites allow that.
    $section = $entry->getSection();
    $section->propagationMethod = craft\enums\PropagationMethod::Custom;
    expect(Craft::$app->getEntries()->saveSection($section))->toBeTrue();
    $localized = Entry::find()->id($entry->id)->siteId($secondary->id)->status(null)->one();
    Craft::$app->getElements()->deleteElementForSite($localized);
    expect(Entry::find()->id($entry->id)->siteId($secondary->id)->status(null)->one())->toBeNull();

    $result = Navigation::$plugin->getNodes()->copyNodesToSite($menu->id, $primary->id, [$node->id], $secondary->id, false, true);
    expect($result['successCount'])->toBe(1);
    expect($result['skippedLinkedElementRemapCount'])->toBe(1);
    expect($result['remappedLinkedElementCount'])->toBe(0);

    $copy = Node::find()->id($result['copiedNodeIds'][0])->siteId($secondary->id)->status(null)->one();
    expect($copy->getElementSiteId())->toBe($primary->id);
    expect($copy->title)->toBe('Hello');
    expect($copy->hasOverriddenTitle())->toBeFalse();
});

it('titles a copy after the element a copy event links it to', function() {
    [$primary, $secondary, $menu, $entry] = copyToSiteLinkedTitleFixture();
    $node = F::entryNode($menu, $entry);
    $handler = static function(verbb\navigation\events\CopyNodeToSiteEvent $event) use ($primary) {
        $event->targetSettings->linkedElementSiteId = $primary->id;
    };
    yii\base\Event::on(verbb\navigation\services\Nodes::class, verbb\navigation\services\Nodes::EVENT_BEFORE_COPY_NODE_TO_SITE, $handler);

    try {
        $copy = copyToSiteLinkedTitleCopy($menu, $primary->id, $node, $secondary->id, true);
    } finally {
        yii\base\Event::off(verbb\navigation\services\Nodes::class, verbb\navigation\services\Nodes::EVENT_BEFORE_COPY_NODE_TO_SITE, $handler);
    }

    expect($copy->getElementSiteId())->toBe($primary->id);
    expect($copy->title)->toBe('Hello');
    expect($copy->hasOverriddenTitle())->toBeFalse();
});

it('titles remapped children in a deep copy after their target site elements', function() {
    [$primary, $secondary, $menu, $entry] = copyToSiteLinkedTitleFixture();
    $parent = F::customNode($menu, 'Parent', '/parent');
    $child = F::entryNode($menu, $entry, $parent);

    $result = Navigation::$plugin->getNodes()->copyNodesToSite($menu->id, $primary->id, [$parent->id], $secondary->id, true, true);
    expect($result['successCount'])->toBe(2);

    $copies = Node::find()->id($result['copiedNodeIds'])->siteId($secondary->id)->status(null)->all();
    $childCopy = array_values(array_filter($copies, static fn(Node $copy) => (int)$copy->elementId === (int)$entry->id))[0];
    expect($childCopy->title)->toBe('Bonjour');
    expect($childCopy->hasOverriddenTitle())->toBeFalse();
});
