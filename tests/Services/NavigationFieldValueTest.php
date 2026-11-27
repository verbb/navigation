<?php

use craft\fieldlayoutelements\CustomField;
use craft\models\Section;
use Tests\Support\Fixtures\NavigationFixtureFactory as F;
use verbb\navigation\fields\NavigationField;
use verbb\navigation\variables\NavigationVariable;

function navigationFieldValueFixture(): array
{
    $menu = F::menu();
    F::customNode($menu, 'Public field node', '/public-field-node');
    F::disabledCustomNode($menu, 'Disabled field node', '/disabled-field-node');

    $section = F::entrySection();
    $type = $section->getEntryTypes()[0];
    $field = new NavigationField(['name' => 'Selected menu', 'handle' => 'selectedMenu' . uniqid()]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    $layout = $type->getFieldLayout();
    $tab = $layout->getTabs()[0];
    $tab->setElements(array_merge($tab->getElements(), [Craft::$app->getFields()->createLayoutElement([
        'type' => CustomField::class,
        'fieldUid' => $field->uid,
    ])]));
    expect(Craft::$app->getEntries()->saveEntryType($type))->toBeTrue();

    return [$menu, $section, $field];
}

function navigationFieldRenderedTitles(mixed $value): array
{
    return array_map(fn($node) => $node->title, (new NavigationVariable())->nodes($value)->all());
}

function navigationFieldReloadedValue(Section $section, int $entryId, NavigationField $field): mixed
{
    $entry = craft\elements\Entry::find()->sectionId($section->id)->id($entryId)->status(null)->one();

    return $entry->getFieldValue($field->handle);
}

it('keeps a menu handle saved in a Navigation field', function() {
    [$menu, $section, $field] = navigationFieldValueFixture();
    $entry = F::entries(1, $section)[0];

    $entry->setFieldValueFromRequest($field->handle, $menu->handle);
    expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();

    $value = navigationFieldReloadedValue($section, $entry->id, $field);
    expect($value)->toBe($menu->handle);
    expect(navigationFieldRenderedTitles($value))->toBe(['Public field node']);
});

it('rejects a posted Navigation field value that is not a menu handle', function() {
    [$menu, $section, $field] = navigationFieldValueFixture();
    $entry = F::entries(1, $section)[0];

    // A hand-edited entry form can post node query criteria instead of a handle.
    $entry->setFieldValueFromRequest($field->handle, ['handle' => $menu->handle, 'status' => '']);

    expect(Craft::$app->getElements()->saveElement($entry))->toBeFalse();
    expect($entry->getErrors($field->handle) ?: $entry->getErrors("field:{$field->handle}"))->not->toBeEmpty();

    // The form re-renders with the error rather than failing on the rejected array.
    $view = Craft::$app->getView();
    $templateMode = $view->getTemplateMode();
    $view->setTemplateMode(craft\web\View::TEMPLATE_MODE_CP);

    try {
        expect($field->getInputHtml($entry->getFieldValue($field->handle), $entry))->toContain('<select');
    } finally {
        $view->setTemplateMode($templateMode);
    }

    // Nothing was stored.
    expect(navigationFieldReloadedValue($section, $entry->id, $field))->toBeNull();
});

it('never stores or returns query criteria from a Navigation field', function() {
    [$menu, $section, $field] = navigationFieldValueFixture();
    $entry = F::entries(1, $section)[0];

    // Saves that skip validation, such as drafts, still serialise only a handle.
    $entry->setFieldValueFromRequest($field->handle, ['handle' => $menu->handle, 'status' => '']);
    expect(Craft::$app->getElements()->saveElement($entry, false))->toBeTrue();

    $stored = navigationFieldReloadedValue($section, $entry->id, $field);
    expect($stored)->toBe($menu->handle);
    expect(navigationFieldRenderedTitles($stored))->toBe(['Public field node']);

    // Content stored before the field normalised its value is read back without criteria.
    $siteId = Craft::$app->getSites()->getPrimarySite()->id;
    $layoutField = $entry->getFieldLayout()->getFieldByHandle($field->handle);
    Craft::$app->getDb()->createCommand()->update('{{%elements_sites}}', [
        // The column is JSON, so pass the array itself; a pre-encoded string would be stored as a JSON string.
        'content' => [$layoutField->layoutElement->uid => ['handle' => $menu->handle, 'status' => '']],
    ], ['elementId' => $entry->id, 'siteId' => $siteId])->execute();
    Craft::$app->getElements()->invalidateAllCaches();

    // It keeps only its handle, so the entry still shows its menu, without the criteria.
    $legacy = navigationFieldReloadedValue($section, $entry->id, $field);
    expect($legacy)->toBe($menu->handle);
    expect(navigationFieldRenderedTitles($legacy))->toBe(['Public field node']);

    // An entry holding such content still saves with validation. Craft keeps unchanged
    // field content as stored, and it's still read back as the handle.
    $existing = craft\elements\Entry::find()->sectionId($section->id)->id($entry->id)->status(null)->one();
    $existing->title = 'Resaved entry';
    expect(Craft::$app->getElements()->saveElement($existing))->toBeTrue();
    expect(navigationFieldReloadedValue($section, $entry->id, $field))->toBe($menu->handle);
});

it('reads a stored array without a handle as an empty field', function() {
    [$menu, $section, $field] = navigationFieldValueFixture();
    $entry = F::entries(1, $section)[0];
    $siteId = Craft::$app->getSites()->getPrimarySite()->id;
    $layoutField = $entry->getFieldLayout()->getFieldByHandle($field->handle);
    Craft::$app->getDb()->createCommand()->update('{{%elements_sites}}', [
        'content' => [$layoutField->layoutElement->uid => ['status' => '']],
    ], ['elementId' => $entry->id, 'siteId' => $siteId])->execute();
    Craft::$app->getElements()->invalidateAllCaches();

    expect(navigationFieldReloadedValue($section, $entry->id, $field))->toBeNull();

    $existing = craft\elements\Entry::find()->sectionId($section->id)->id($entry->id)->status(null)->one();
    expect(Craft::$app->getElements()->saveElement($existing))->toBeTrue();
});
