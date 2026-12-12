<?php

use Tests\Support\Fixtures\NavigationFixtureFactory as F;
use verbb\navigation\elements\Node;
use verbb\navigation\helpers\ImportExportHelper;

it('preserves shared node translations and site status when restoring a backup', function() {
    $site = F::secondarySite();
    $menu = F::menu();
    $field = F::addPlainTextFieldToMenu($menu);
    $field->translationMethod = craft\base\Field::TRANSLATION_METHOD_SITE;
    expect(Craft::$app->fields->saveField($field))->toBeTrue();
    $node = F::customNodeWithField($menu, $field, 'Primary field');
    $localized = Node::find()->id($node->id)->siteId($site->id)->one();
    $localized->title = 'Translated title';
    $localized->setEnabledForSite(false);
    $localized->setFieldValue($field->handle, 'Translated field');
    expect(Craft::$app->elements->saveElement($localized, true, false))->toBeTrue();
    $original = Node::find()->id($node->id)->siteId($site->id)->status(null)->one();
    expect($original->title)->toBe('Translated title');
    expect($original->getFieldValue($field->handle))->toBe('Translated field');
    expect($original->getEnabledForSite())->toBeFalse();

    $result = ImportExportHelper::importMenuFromJson(ImportExportHelper::generateMenuExport($menu), 'update');
    expect($result->errors)->toBe([]);
    $restored = Node::find()->menuId($menu->id)->siteId($site->id)->status(null)->one();
    expect($restored->title)->toBe($original->title);
    expect($restored->getFieldValue($field->handle))->toBe($original->getFieldValue($field->handle));
    expect($restored->getEnabledForSite())->toBeFalse();
    $primary = Node::find()->menuId($menu->id)->siteId(Craft::$app->sites->getPrimarySite()->id)->one();
    expect($primary->title)->toBe($node->title);
    expect($primary->getFieldValue($field->handle))->toBe('Primary field');
    expect($primary->getEnabledForSite())->toBeTrue();
});

it('keeps a disabled node disabled on every site after an import', function(string $type) {
    F::secondarySite();
    $menu = F::menu();
    $node = $type === 'custom'
        ? F::customNode($menu, 'Hidden', '/hidden')
        : F::elementNode($menu, F::entries(1)[0]);
    $node->enabled = false;
    expect(Craft::$app->elements->saveElement($node))->toBeTrue();

    $statuses = static function(int $menuId): array {
        $statuses = [];

        foreach (Node::find()->menuId($menuId)->site('*')->status(null)->all() as $localized) {
            $statuses[$localized->siteId] = [$localized->enabled, $localized->getEnabledForSite()];
        }

        ksort($statuses);

        return $statuses;
    };

    $payload = ImportExportHelper::generateMenuExport($menu);
    $result = ImportExportHelper::importMenuFromJson($payload);

    expect($result->errors)->toBe([])
        ->and(count($statuses($menu->id)))->toBeGreaterThan(1)
        ->and($statuses($result->menu->id))->toBe($statuses($menu->id));
})->with(['custom', 'element']);
