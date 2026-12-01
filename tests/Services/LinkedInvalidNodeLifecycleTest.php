<?php

use craft\elements\Entry;
use Tests\Support\Fixtures\NavigationFixtureFactory as F;
use verbb\navigation\elements\Node;

/**
 * A node whose field value no longer meets its field's settings, such as Plain Text over a
 * character limit lowered after it was saved.
 */
function linkedInvalidNodeFixture(): array
{
    $menu = F::menu();
    $field = F::addPlainTextFieldToMenu($menu);
    $entry = F::entries(1)[0];
    $node = F::entryNode($menu, $entry);
    $node->setFieldValue($field->handle, 'Featured item');
    expect(Craft::$app->getElements()->saveElement($node))->toBeTrue();

    $field = Craft::$app->getFields()->getFieldById($field->id);
    $field->charLimit = 5;
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();

    // The menu's field layout keeps the field instance it loaded, so apply the limit there too,
    // as the next request would load it.
    $stored = Node::find()->id($node->id)->status(null)->one();
    $stored->getFieldLayout()->getFieldByHandle($field->handle)->charLimit = 5;
    expect($stored->validate())->toBeFalse();

    return [$entry, $node, $field];
}

it('trashes and restores an entry linked by a node that fails validation', function() {
    [$entry, $node, $field] = linkedInvalidNodeFixture();

    expect(Craft::$app->getElements()->deleteElement($entry))->toBeTrue();

    $trashed = Node::find()->id($node->id)->status(null)->one();
    expect($trashed->enabled)->toBeFalse();
    expect($trashed->getIsDisabledByLinkedElement())->toBeTrue();
    expect($trashed->getFieldValue($field->handle))->toBe('Featured item');

    $entry = Entry::find()->id($entry->id)->trashed()->status(null)->one();
    expect(Craft::$app->getElements()->restoreElement($entry))->toBeTrue();

    $restored = Node::find()->id($node->id)->status(null)->one();
    expect($restored->enabled)->toBeTrue();
    expect($restored->getIsDisabledByLinkedElement())->toBeFalse();
    expect($restored->getFieldValue($field->handle))->toBe('Featured item');
});

it('still validates an edit to a node that fails validation', function() {
    [, $node] = linkedInvalidNodeFixture();
    $node = Node::find()->id($node->id)->status(null)->one();
    $node->title = 'Edited';

    expect(Craft::$app->getElements()->saveElement($node))->toBeFalse();
});

it('brings back a node that fails validation when its entry returns to a site', function() {
    $secondary = F::secondarySite();
    $primary = Craft::$app->getSites()->getPrimarySite();
    [$entry, $node, $field] = linkedInvalidNodeFixture();

    // Entries in sections that let each entry choose its sites can be deleted for one site.
    $section = $entry->getSection();
    $section->propagationMethod = craft\enums\PropagationMethod::Custom;
    expect(Craft::$app->getEntries()->saveSection($section))->toBeTrue();

    $localized = Entry::find()->id($entry->id)->siteId($secondary->id)->status(null)->one();
    expect($localized)->not->toBeNull();
    Craft::$app->getElements()->deleteElementsForSite([$localized]);

    $gone = Node::find()->id($node->id)->siteId($secondary->id)->status(null)->one();
    expect($gone->getIsDisabledByLinkedElement())->toBeTrue();

    $entry = Entry::find()->id($entry->id)->siteId($primary->id)->status(null)->one();
    $entry->setEnabledForSite([$primary->id => true, $secondary->id => true]);
    expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();

    $back = Node::find()->id($node->id)->siteId($secondary->id)->status(null)->one();
    expect($back->getIsDisabledByLinkedElement())->toBeFalse();
    expect($back->enabled && $back->getEnabledForSite())->toBeTrue();
    expect($back->getFieldValue($field->handle))->toBe('Featured item');
});
