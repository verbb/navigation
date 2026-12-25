<?php

declare(strict_types=1);

use Tests\Support\Fixtures\NavigationFixtureFactory;
use Tests\Support\Fixtures\PluginMigrationFixture as Source;
use verbb\navigation\Navigation;
use verbb\navigation\elements\Node;
use verbb\navigation\migrations\plugins\MigrateFromFreeNav;
use verbb\navigation\migrations\plugins\MigrateFromNavkit;

// The fixture's provider nodes are entries on both sites, standing in for FreeNav
// and Navkit node elements. Their elements_sites rows hold each site's title and status.
function siteContentFixtureLocale(int $elementId, int $siteId, array $values): void
{
    Craft::$app->getDb()->createCommand()->update('{{%elements_sites}}', $values, ['elementId' => $elementId, 'siteId' => $siteId])->execute();
}

function siteContentFixtureEntryUrl(int $entryId, int $siteId): ?string
{
    return craft\elements\Entry::find()->id($entryId)->siteId($siteId)->status(null)->one()?->getUrl();
}

function siteContentFixtureNode(int $menuId, int $siteId, string $title): ?Node
{
    return Node::find()->menuId($menuId)->siteId($siteId)->status(null)->title($title)->one();
}

it('migrates each site’s node title and status from FreeNav', function() {
    Source::with('free-nav', function($f) {
        siteContentFixtureLocale($f['parent']->id, $f['secondary']->id, ['title' => 'Provider node FR']);
        siteContentFixtureLocale($f['child']->id, $f['secondary']->id, ['title' => 'Provider child FR', 'enabled' => false]);

        $result = Navigation::$plugin->createMigrator(MigrateFromFreeNav::class, ['handle' => $f['handle']])->run();
        expect($result->ok)->toBeTrue(json_encode($result->lines));

        $menu = Navigation::$plugin->getMenus()->getMenuByHandle($f['handle']);
        $primary = Node::find()->menuId($menu->id)->siteId($f['primary']->id)->status(null)->all();
        $secondary = Node::find()->menuId($menu->id)->siteId($f['secondary']->id)->status(null)->all();

        expect(array_map(fn(Node $node) => $node->title, $primary))->toBe(['Provider node 1', 'Provider node 2', 'Provider node 3'])
            ->and(array_map(fn(Node $node) => $node->title, $secondary))->toBe(['Provider node FR', 'Provider child FR', 'Provider node 3'])
            ->and($primary[1]->getEnabledForSite())->toBeTrue()
            ->and($secondary[1]->getEnabledForSite())->toBeFalse()
            ->and($secondary[0]->getEnabledForSite())->toBeTrue()
            ->and($secondary[1]->getParent()?->id)->toBe($secondary[0]->id)
            // Site overrides keep the node's URL and suffix on the other sites.
            ->and($secondary[0]->getRawUrl())->toBe('/provider-0')
            ->and($secondary[0]->getUrl())->toBe('/provider-0?source=migration')
            ->and($secondary[1]->urlSuffix)->toBe('?source=migration')
            ->and($secondary[1]->elementId)->toBe($f['linked']->id)
            // The entry node links to the entry's own secondary-site version.
            ->and($secondary[1]->getElementSiteId())->toBe($f['secondary']->id)
            // The test app shows `index.php?p=`, so the suffix joins the entry URL's query with `&`.
            ->and($secondary[1]->getUrl())->toBe(str_contains($entryUrl = siteContentFixtureEntryUrl($f['linked']->id, $f['secondary']->id), '?') ? $entryUrl . '&source=migration' : $entryUrl . '?source=migration')
            ->and($secondary[2]->getUrl())->toBe('/provider-2?source=migration');
    });
});

it('migrates FreeNav nodes that only exist on a secondary site', function() {
    Source::with('free-nav', function($f) {
        $db = Craft::$app->getDb();
        $db->createCommand()->update('{{%freenav_menus}}', ['propagationMethod' => 'none'], ['handle' => $f['handle']])->execute();

        // With propagation set to "none", each FreeNav node only has content on its own site.
        $parentId = $f['parent']->id;
        $childId = $f['child']->id;
        $frOnlyId = (int)(new craft\db\Query())->select('id')->from('{{%freenav_nodes}}')->where(['not in', 'id', [$parentId, $childId]])->scalar();
        $db->createCommand()->update('{{%elements}}', ['enabled' => true], ['id' => $frOnlyId])->execute();
        $db->createCommand()->delete('{{%elements_sites}}', ['elementId' => [$parentId, $childId], 'siteId' => $f['secondary']->id])->execute();
        $db->createCommand()->delete('{{%elements_sites}}', ['elementId' => $frOnlyId, 'siteId' => $f['primary']->id])->execute();
        siteContentFixtureLocale($frOnlyId, $f['secondary']->id, ['title' => 'Provider FR only']);

        $result = Navigation::$plugin->createMigrator(MigrateFromFreeNav::class, ['handle' => $f['handle']])->run();
        expect($result->ok)->toBeTrue(json_encode($result->lines));

        $menu = Navigation::$plugin->getMenus()->getMenuByHandle($f['handle']);
        $primary = Node::find()->menuId($menu->id)->siteId($f['primary']->id)->status(null)->all();
        $secondary = Node::find()->menuId($menu->id)->siteId($f['secondary']->id)->status(null)->all();

        expect($menu->propagationMethod)->toBe('none')
            ->and(array_map(fn(Node $node) => $node->title, $primary))->toBe(['Provider node 1', 'Provider node 2'])
            ->and(array_map(fn(Node $node) => $node->title, $secondary))->toBe(['Provider FR only'])
            ->and($secondary[0]->getUrl())->toBe('/provider-2?source=migration')
            ->and($secondary[0]->getEnabledForSite())->toBeTrue();
    });
});

it('migrates each site’s node title and status from Navkit', function() {
    Source::with('navkit', function($f) {
        siteContentFixtureLocale($f['parent']->id, $f['primary']->id, ['enabled' => false]);
        siteContentFixtureLocale($f['parent']->id, $f['secondary']->id, ['title' => 'Provider node FR']);

        $result = Navigation::$plugin->createMigrator(MigrateFromNavkit::class, ['handle' => $f['handle']])->run();
        expect($result->ok)->toBeTrue(json_encode($result->lines));

        $menu = Navigation::$plugin->getMenus()->getMenuByHandle($f['handle']);
        $primary = Node::find()->menuId($menu->id)->siteId($f['primary']->id)->status(null)->all();
        $secondary = Node::find()->menuId($menu->id)->siteId($f['secondary']->id)->status(null)->all();

        expect($primary[0]->title)->toBe('Provider node 1')
            ->and($primary[0]->getEnabledForSite())->toBeFalse()
            ->and($secondary[0]->title)->toBe('Provider node FR')
            ->and($secondary[0]->getEnabledForSite())->toBeTrue()
            ->and($secondary[0]->getRawUrl())->toBe('/provider-0')
            ->and($secondary[1]->elementId)->toBe($f['linked']->id)
            // Navkit's linked site applies on every site.
            ->and($primary[1]->getElementSiteId())->toBe($f['secondary']->id)
            ->and($secondary[1]->getElementSiteId())->toBe($f['secondary']->id)
            ->and($secondary[1]->getUrl())->toBe(siteContentFixtureEntryUrl($f['linked']->id, $f['secondary']->id))
            // A node disabled on the primary site no longer goes live there.
            ->and(Node::find()->menuId($menu->id)->siteId($f['primary']->id)->title('Provider node 1')->one())->toBeNull()
            ->and(Node::find()->menuId($menu->id)->siteId($f['secondary']->id)->title('Provider node FR')->one())->not->toBeNull();
    });
});

it('skips a FreeNav node whose only content is on a site the menu is disabled for', function() {
    Source::with('free-nav', function($f) {
        $db = Craft::$app->getDb();
        $menuId = (int)(new craft\db\Query())->select('id')->from('{{%freenav_menus}}')->where(['handle' => $f['handle']])->scalar();
        $db->createCommand()->update('{{%freenav_menus}}', ['propagationMethod' => 'none'], ['id' => $menuId])->execute();
        $db->createCommand()->update('{{%freenav_menu_sites}}', ['enabled' => false], ['menuId' => $menuId, 'siteId' => $f['secondary']->id])->execute();
        $parentId = $f['parent']->id;
        $childId = $f['child']->id;
        $otherId = (int)(new craft\db\Query())->select('id')->from('{{%freenav_nodes}}')->where(['not in', 'id', [$parentId, $childId]])->scalar();
        $db->createCommand()->delete('{{%elements_sites}}', ['elementId' => $otherId, 'siteId' => $f['primary']->id])->execute();

        $result = Navigation::$plugin->createMigrator(MigrateFromFreeNav::class, ['handle' => $f['handle']])->run();
        expect($result->ok)->toBeTrue(json_encode($result->lines));

        $menu = Navigation::$plugin->getMenus()->getMenuByHandle($f['handle']);
        $primary = Node::find()->menuId($menu->id)->siteId($f['primary']->id)->status(null)->all();
        $warnings = array_filter($result->lines, static fn($line): bool => $line->level === 'warning' && str_contains($line->message, 'Provider node 3'));

        expect(array_map(fn(Node $node) => $node->title, $primary))->toBe(['Provider node 1', 'Provider node 2'])
            ->and($warnings)->toHaveCount(1);
    });
});

it('disables a migrated FreeNav entry node on a site where its entry is disabled', function() {
    Source::with('free-nav', function($f) {
        // The linked entry is disabled on the secondary site only.
        siteContentFixtureLocale($f['linked']->id, $f['secondary']->id, ['enabled' => false]);

        $result = Navigation::$plugin->createMigrator(MigrateFromFreeNav::class, ['handle' => $f['handle']])->run();
        expect($result->ok)->toBeTrue(json_encode($result->lines));

        $menu = Navigation::$plugin->getMenus()->getMenuByHandle($f['handle']);
        $primary = Node::find()->menuId($menu->id)->siteId($f['primary']->id)->status(null)->all();
        $secondary = Node::find()->menuId($menu->id)->siteId($f['secondary']->id)->status(null)->all();

        expect($primary[1]->elementId)->toBe($f['linked']->id)
            ->and($primary[1]->getEnabledForSite())->toBeTrue()
            ->and($secondary[1]->getEnabledForSite())->toBeFalse()
            // The custom URL node beside it is unaffected.
            ->and($secondary[0]->getEnabledForSite())->toBeTrue();
    });
});

it('moves the children of a skipped FreeNav node up to its parent', function() {
    Source::with('free-nav', function($f) {
        $db = Craft::$app->getDb();
        $menu = (new craft\db\Query())->from('{{%freenav_menus}}')->where(['handle' => $f['handle']])->one();
        $db->createCommand()->update('{{%freenav_menus}}', ['propagationMethod' => 'none'], ['id' => $menu['id']])->execute();
        $db->createCommand()->update('{{%freenav_menu_sites}}', ['enabled' => false], ['menuId' => $menu['id'], 'siteId' => $f['secondary']->id])->execute();

        // Order the tree as: Provider node 3, Provider node 1 > Provider node 2. Then give
        // Provider node 1 content only on the disabled secondary site, so it's skipped.
        $otherId = (int)(new craft\db\Query())->select('id')->from('{{%freenav_nodes}}')->where(['not in', 'id', [$f['parent']->id, $f['child']->id]])->scalar();
        $other = craft\elements\Entry::find()->id($otherId)->status(null)->one();
        $parent = craft\elements\Entry::find()->id($f['parent']->id)->status(null)->one();
        Craft::$app->getStructures()->moveBefore((int)$menu['structureId'], $other, $parent);
        $db->createCommand()->delete('{{%elements_sites}}', ['elementId' => $f['parent']->id, 'siteId' => $f['primary']->id])->execute();

        $result = Navigation::$plugin->createMigrator(MigrateFromFreeNav::class, ['handle' => $f['handle']])->run();
        expect($result->ok)->toBeTrue(json_encode($result->lines));

        $navigationMenu = Navigation::$plugin->getMenus()->getMenuByHandle($f['handle']);
        $nodes = [];

        foreach (Node::find()->menuId($navigationMenu->id)->siteId($f['primary']->id)->status(null)->all() as $node) {
            $nodes[$node->title] = $node;
        }

        // The child of the skipped node moves up to the root, not under its previous sibling.
        expect(array_keys($nodes))->toEqualCanonicalizing(['Provider node 3', 'Provider node 2'])
            ->and($nodes['Provider node 2']->getParent())->toBeNull()
            ->and($nodes['Provider node 2']->level)->toBe(1);
    });
});

it('skips a Navkit node whose only content is on a site the menu is disabled for', function() {
    Source::with('navkit', function($f) {
        $db = Craft::$app->getDb();
        // Yii encodes arrays for the JSON column itself.
        $settings = ['propagationMethod' => 'all', 'maxLevels' => 3, 'siteSettings' => [
            $f['primary']->uid => ['enabledByDefault' => true],
            $f['secondary']->uid => ['enabledByDefault' => false],
        ]];
        $db->createCommand()->update('{{%navkit_menus}}', ['settings' => $settings], ['handle' => $f['handle']])->execute();
        $otherId = (int)(new craft\db\Query())->select('id')->from('{{%navkit_nodes}}')->where(['not in', 'id', [$f['parent']->id, $f['child']->id]])->scalar();
        $db->createCommand()->delete('{{%elements_sites}}', ['elementId' => $otherId, 'siteId' => $f['primary']->id])->execute();

        $result = Navigation::$plugin->createMigrator(MigrateFromNavkit::class, ['handle' => $f['handle']])->run();
        expect($result->ok)->toBeTrue(json_encode($result->lines));

        $menu = Navigation::$plugin->getMenus()->getMenuByHandle($f['handle']);
        $primary = Node::find()->menuId($menu->id)->siteId($f['primary']->id)->status(null)->all();
        $warnings = array_filter($result->lines, static fn($line): bool => $line->level === 'warning' && str_contains($line->message, 'Skipped Navkit node'));

        expect(array_map(fn(Node $node) => $node->title, $primary))->toBe(['Provider node 1', 'Provider node 2'])
            ->and($primary[1]->getParent()?->id)->toBe($primary[0]->id)
            ->and($warnings)->toHaveCount(1);
    });
});

it('migrates the Navigate tree from the configured primary site', function() {
    Source::with('navigate', function($f) {
        $sites = Craft::$app->getSites();
        $primary = clone $f['secondary'];
        $primary->primary = true;

        try {
            expect($sites->saveSite($primary))->toBeTrue();
            $sites->refreshSites();
            expect($sites->getPrimarySite()->id)->toBe($primary->id);

            $result = Navigation::$plugin->createMigrator(\verbb\navigation\migrations\plugins\MigrateFromNavigate::class, ['handle' => $f['handle']])->run();
            expect($result->ok)->toBeTrue(json_encode($result->lines));
            $menu = Navigation::$plugin->getMenus()->getMenuByHandle($f['handle']);
            expect(Node::find()->menuId($menu->id)->siteId($primary->id)->one()->title)->toBe($primary->handle);
        } finally {
            $original = clone $sites->getSiteById($f['primary']->id);
            $original->primary = true;
            expect($sites->saveSite($original))->toBeTrue();
            $sites->refreshSites();
        }
    });
});

it('keeps the available Navigate tree when the primary site has no rows', function() {
    Source::with('navigate', function($f) {
        Craft::$app->getDb()->createCommand()->delete('{{%navigate_nodes}}', ['siteId' => $f['primary']->id])->execute();
        $result = Navigation::$plugin->createMigrator(\verbb\navigation\migrations\plugins\MigrateFromNavigate::class, ['handle' => $f['handle']])->run();
        expect($result->ok)->toBeTrue(json_encode($result->lines));

        $menu = Navigation::$plugin->getMenus()->getMenuByHandle($f['handle']);
        expect(Node::find()->menuId($menu->id)->siteId($f['secondary']->id)->one()->title)->toBe($f['secondary']->handle);
    });
});

it('copies a Navkit menu’s node field layout so its field values have somewhere to go', function() {
    Source::with('navkit', function($f) {
        $fieldMenu = NavigationFixtureFactory::menu();
        $field = NavigationFixtureFactory::addPlainTextFieldToMenu($fieldMenu);
        $layout = craft\models\FieldLayout::createFromConfig($fieldMenu->getFieldLayout()->getConfig());
        $layout->type = craft\elements\Entry::class;
        $layout->resetUids();

        // Stands in for the layout elements Navkit provides for its own nodes.
        $tab = $layout->getTabs()[0];
        $tab->setElements([...$tab->getElements(), new verbb\navigation\fieldlayoutelements\ClassesField()]);
        expect(Craft::$app->getFields()->saveLayout($layout))->toBeTrue();

        Craft::$app->getDb()->createCommand()->update('{{%navkit_menus}}', ['fieldLayoutId' => $layout->id], ['handle' => $f['handle']])->execute();

        $result = Navigation::$plugin->createMigrator(MigrateFromNavkit::class, ['handle' => $f['handle']])->run();
        expect($result->ok)->toBeTrue(json_encode($result->lines));

        $menu = Navigation::$plugin->getMenus()->getMenuByHandle($f['handle']);
        $migrated = $menu->getFieldLayout();
        $node = Node::find()->menuId($menu->id)->siteId($f['primary']->id)->status(null)->one();
        $node->setFieldValue($field->handle, 'Badge');

        expect($migrated->id)->not->toBe($layout->id)
            ->and(array_map(fn($customField) => $customField->uid, $migrated->getCustomFields()))->toBe([$field->uid])
            ->and($migrated->isFieldIncluded('classes'))->toBeFalse()
            ->and(Craft::$app->getElements()->saveElement($node))->toBeTrue()
            ->and(Node::find()->id($node->id)->siteId($f['primary']->id)->status(null)->one()->getFieldValue($field->handle))->toBe('Badge');
    });
});
