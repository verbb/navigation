<?php

declare(strict_types=1);

use craft\elements\Entry;
use craft\enums\PropagationMethod;
use craft\fieldlayoutelements\CustomField;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\fields\Matrix;
use craft\fields\PlainText;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use Tests\Support\Fixtures\NavigationFixtureFactory as F;
use verbb\navigation\controllers\MenusController;
use verbb\navigation\elements\Menu;
use verbb\navigation\models\MenuSettings;
use verbb\navigation\Navigation;

// Builds a menu whose Menu Fields layout holds a Matrix field and a plain text field.
function duplicateNestedContentMenu(PropagationMethod $propagation): array
{
    $suffix = uniqid();

    $entryType = new EntryType(['name' => 'Menu Block ' . $suffix, 'handle' => 'menuBlock' . $suffix]);
    $entryTypeLayout = new FieldLayout(['type' => Entry::class]);
    $entryTypeTab = new FieldLayoutTab(['name' => 'Content', 'layout' => $entryTypeLayout]);
    $entryTypeTab->setElements([new EntryTitleField()]);
    $entryTypeLayout->setTabs([$entryTypeTab]);
    $entryType->setFieldLayout($entryTypeLayout);

    if (!Craft::$app->getEntries()->saveEntryType($entryType)) {
        throw new RuntimeException('Failed saving entry type fixture: ' . json_encode($entryType->getErrors()));
    }

    $matrix = new Matrix(['name' => 'Menu Blocks ' . $suffix, 'handle' => 'menuBlocks' . $suffix, 'propagationMethod' => $propagation]);
    $matrix->setEntryTypes([$entryType]);
    $text = new PlainText(['name' => 'Menu Text ' . $suffix, 'handle' => 'menuText' . $suffix]);

    foreach ([$matrix, $text] as $field) {
        if (!Craft::$app->getFields()->saveField($field)) {
            throw new RuntimeException('Failed saving field fixture: ' . json_encode($field->getErrors()));
        }
    }

    $secondary = F::secondarySite();
    $menu = F::menu();

    $layout = new FieldLayout(['type' => Menu::class]);
    $tab = new FieldLayoutTab(['name' => 'Content', 'layout' => $layout]);
    $tab->setElements([new CustomField($matrix), new CustomField($text)]);
    $layout->setTabs([$tab]);
    $menu->setMenuFieldLayout($layout);

    if (!Navigation::$plugin->getMenus()->saveMenu($menu)) {
        throw new RuntimeException('Failed saving menu field layout fixture: ' . json_encode($menu->getErrors()));
    }

    $menu = Navigation::$plugin->getMenus()->getMenuById($menu->id);
    $primary = Craft::$app->getSites()->getPrimarySite();

    expect($menu->getSiteIds())->toContain($secondary->id);

    // Give each site its own block where the field keeps content per site.
    foreach ([$primary->id => 'Primary block', $secondary->id => 'Secondary block'] as $siteId => $title) {
        if ($propagation === PropagationMethod::All && $siteId !== $primary->id) {
            continue;
        }

        $content = Menu::find()->id($menu->id)->siteId($siteId)->status(null)->one();
        $content->setFieldValue($matrix->handle, [
            'sortOrder' => ['new1'],
            'entries' => ['new1' => ['type' => $entryType->handle, 'title' => $title, 'enabled' => true]],
        ]);
        $content->setFieldValue($text->handle, $title . ' text');

        if (!Craft::$app->getElements()->saveElement($content)) {
            throw new RuntimeException('Failed saving menu content fixture: ' . json_encode($content->getErrors()));
        }
    }

    return [$menu, $matrix, $text, $primary->id, $secondary->id];
}

function duplicateNestedContentCopy(MenuSettings $menu): MenuSettings
{
    $before = array_column(Navigation::$plugin->getMenus()->getAllMenus(), 'id');

    boundaryRequest(function() use ($menu) {
        Craft::$app->request->setBodyParams(['id' => $menu->id]);
        $response = (new MenusController('menus', Navigation::$plugin))->actionDuplicateMenu();

        expect($response->statusCode)->toBe(200);
    });

    Navigation::$plugin->getMenus()->resetCache();
    $copies = array_values(array_filter(Navigation::$plugin->getMenus()->getAllMenus(), fn($m) => !in_array($m->id, $before)));

    expect($copies)->toHaveCount(1);

    return $copies[0];
}

function duplicateNestedContentBlocks(int $menuId, int $siteId, string $handle): array
{
    $content = Menu::find()->id($menuId)->siteId($siteId)->status(null)->one();

    return $content->getFieldValue($handle)->status(null)->all();
}

it('gives a duplicated menu its own nested-entry menu content', function(PropagationMethod $propagation) {
    [$menu, $matrix, $text, $primaryId, $secondaryId] = duplicateNestedContentMenu($propagation);
    $copy = duplicateNestedContentCopy($menu);

    $expected = [
        $primaryId => 'Primary block',
        $secondaryId => $propagation === PropagationMethod::All ? 'Primary block' : 'Secondary block',
    ];

    foreach ($expected as $siteId => $title) {
        $sourceBlocks = duplicateNestedContentBlocks($menu->id, $siteId, $matrix->handle);
        $copyBlocks = duplicateNestedContentBlocks($copy->id, $siteId, $matrix->handle);

        expect($sourceBlocks)->toHaveCount(1)
            ->and($copyBlocks)->toHaveCount(1)
            ->and($copyBlocks[0]->title)->toBe($title)
            ->and($copyBlocks[0]->id)->not->toBe($sourceBlocks[0]->id)
            ->and($copyBlocks[0]->getPrimaryOwnerId())->toBe($copy->id)
            ->and($sourceBlocks[0]->getPrimaryOwnerId())->toBe($menu->id);
    }

    // The source's nested entries must not gain the copy as a second owner.
    $sourceBlockIds = (new craft\db\Query())
        ->select('elementId')
        ->from('{{%elements_owners}}')
        ->where(['ownerId' => $menu->id])
        ->column();
    $sharedOwners = (int)(new craft\db\Query())
        ->from('{{%elements_owners}}')
        ->where(['elementId' => $sourceBlockIds, 'ownerId' => $copy->id])
        ->count();

    expect($sharedOwners)->toBe(0);

    // Plain menu fields still copy by value.
    foreach ([$primaryId, $secondaryId] as $siteId) {
        $sourceContent = Menu::find()->id($menu->id)->siteId($siteId)->status(null)->one();
        $copyContent = Menu::find()->id($copy->id)->siteId($siteId)->status(null)->one();

        expect($copyContent->getFieldValue($text->handle))->not->toBeNull()
            ->and($copyContent->getFieldValue($text->handle))->toBe($sourceContent->getFieldValue($text->handle));
    }

    // Editing the copy's block leaves the source's block alone.
    $copyBlock = duplicateNestedContentBlocks($copy->id, $primaryId, $matrix->handle)[0];
    $copyBlock->title = 'Edited in the copy';

    expect(Craft::$app->getElements()->saveElement($copyBlock))->toBeTrue()
        ->and(duplicateNestedContentBlocks($menu->id, $primaryId, $matrix->handle)[0]->title)->toBe('Primary block');
})->with([
    'shared across sites' => [PropagationMethod::All],
    'per site' => [PropagationMethod::None],
]);
