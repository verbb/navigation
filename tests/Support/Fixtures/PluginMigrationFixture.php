<?php

declare(strict_types=1);

namespace Tests\Support\Fixtures;

use Craft;
use craft\db\Migration;
use craft\models\Structure;
use ReflectionProperty;
use RuntimeException;

/** Source-table contracts from Navkit 1.0.0, FreeNav 5.1.4, MenuBuilder 1.0.0 TKA Navigation 1.0, Menu 1.0.0 and Olivemenus 5.0.1. */
final class PluginMigrationFixture
{
    public static function with(string $provider, callable $callback, bool $legacyFreeNav = false): mixed
    {
        if (getenv('ENVIRONMENT') !== 'testing') {
            throw new RuntimeException('Migration fixtures require the isolated test environment.');
        }
        $tables = match ($provider) {
            'navigate' => ['navigate_navigations', 'navigate_nodes'],
            'menu' => ['menu_menus', 'menu_nodes', 'menu_menus_sites'],
            'navkit' => ['navkit_menus', 'navkit_nodes'],
            'free-nav' => ['freenav_menus', 'freenav_menu_sites', 'freenav_nodes'],
            'menu-builder' => ['menubuilder_groups', 'menubuilder_items'],
            'tka-navigation' => ['tka_navigations', 'tka_navigations_sites'],
            'olivemenus' => ['olivemenus', 'olivemenus_items'],
        };
        $db = Craft::$app->getDb();
        foreach ($tables as $table) {
            if ($db->tableExists('{{%' . $table . '}}')) {
                throw new RuntimeException("Refusing to replace existing source table: $table");
            }
        }
        $plugins = Craft::$app->getPlugins();
        $plugins->loadPlugins();
        $property = new ReflectionProperty($plugins, '_storedPluginInfo');
        $original = $property->getValue($plugins);
        $migration = new class(['db' => $db]) extends Migration { public function safeUp(): bool { return true; } };
        $migration->compact = true;
        try {
            self::createTables($migration, $provider, $legacyFreeNav);
            // Readiness metadata only. No provider code or importer response is mocked.
            $property->setValue($plugins, $original + [$provider => ['enabled' => false]]);
            return $callback(self::seed($provider, $legacyFreeNav));
        } finally {
            $property->setValue($plugins, $original);
            foreach (array_reverse($tables) as $table) {
                $migration->dropTableIfExists('{{%' . $table . '}}');
            }
            $db->getSchema()->refresh();
        }
    }

    private static function createTables(Migration $m, string $provider, bool $legacy): void
    {
        if ($provider === 'navigate') {
            $m->createTable('{{%navigate_navigations}}', [
                'id' => $m->primaryKey(), 'handle' => $m->string(), 'title' => $m->string(), 'dateDeleted' => $m->dateTime(),
            ]);
            $m->createTable('{{%navigate_nodes}}', [
                'id' => $m->primaryKey(), 'navId' => $m->integer(), 'siteId' => $m->integer(),
                'order' => $m->integer(), 'name' => $m->string(), 'type' => $m->string(), 'url' => $m->string(),
            ]);

            return;
        }

        if ($provider === 'menu') {
            $m->createTable('{{%menu_menus}}', ['id'=>$m->integer()->notNull(), 'structureId'=>$m->integer()->notNull(), 'handle'=>$m->string()->notNull(), 'instructions'=>$m->text(), 'maxLevels'=>$m->smallInteger(), 'sortOrder'=>$m->smallInteger(), 'nodeFieldLayoutId'=>$m->integer(), 'PRIMARY KEY([[id]])']);
            $m->createTable('{{%menu_nodes}}', ['id'=>$m->integer()->notNull(), 'menuId'=>$m->integer()->notNull(), 'type'=>$m->string(64)->notNull(), 'elementId'=>$m->integer(), 'url'=>$m->text(), 'classes'=>$m->string(), 'urlSuffix'=>$m->string(), 'newWindow'=>$m->boolean()->notNull()->defaultValue(false), 'followElement'=>$m->boolean()->notNull()->defaultValue(true), 'customAttributes'=>$m->text(), 'data'=>$m->text(), 'PRIMARY KEY([[id]])']);
            $m->createTable('{{%menu_menus_sites}}', ['id'=>$m->primaryKey(), 'menuId'=>$m->integer()->notNull(), 'siteId'=>$m->integer()->notNull(), 'enabled'=>$m->boolean()->notNull()->defaultValue(true)]);
            return;
        }
        if ($provider === 'tka-navigation') {
            $m->createTable('{{%tka_navigations}}', ['id'=>$m->integer()->notNull(), 'handle'=>$m->string()->notNull(), 'PRIMARY KEY([[id]])']);
            $m->createTable('{{%tka_navigations_sites}}', ['id'=>$m->primaryKey(), 'elementId'=>$m->integer()->notNull(), 'siteId'=>$m->integer()->notNull(), 'nodes'=>$m->mediumText()]);
            $m->createIndex(null, '{{%tka_navigations_sites}}', ['elementId','siteId'], true);
            return;
        }
        if ($provider === 'olivemenus') {
            $m->createTable('{{%olivemenus}}', ['id'=>$m->primaryKey(), 'name'=>$m->string(255)->notNull()->defaultValue(''), 'handle'=>$m->string(255)->notNull()->defaultValue(''), 'site_id'=>$m->integer(11)]);
            $m->createTable('{{%olivemenus_items}}', ['id'=>$m->primaryKey(), 'menu_id'=>$m->integer(11)->notNull(), 'parent_id'=>$m->integer(11)->notNull(), 'item_order'=>$m->integer(11)->notNull()->defaultValue(0), 'name'=>$m->string(255)->notNull()->defaultValue(''), 'entry_id'=>$m->integer(11), 'custom_url'=>$m->string(255), 'class'=>$m->string(255), 'class_parent'=>$m->string(255), 'data_json'=>$m->string(255), 'target'=>$m->string(255)]);
            return;
        }
        if ($provider === 'navkit') {
            $m->createTable('{{%navkit_menus}}', ['id'=>$m->primaryKey(), 'structureId'=>$m->integer(), 'fieldLayoutId'=>$m->integer(), 'name'=>$m->string()->notNull(), 'handle'=>$m->string()->notNull(), 'settings'=>$m->json()]);
            $m->createTable('{{%navkit_nodes}}', ['id'=>$m->integer()->notNull(), 'menuId'=>$m->integer()->notNull(), 'type'=>$m->string(), 'url'=>$m->text(), 'linkedElementId'=>$m->integer(), 'linkedSiteId'=>$m->integer(), 'target'=>$m->string(), 'classes'=>$m->string(), 'rel'=>$m->string(), 'data'=>$m->json(), 'PRIMARY KEY([[id]])']);
            return;
        }
        if ($provider === 'menu-builder') {
            $m->createTable('{{%menubuilder_groups}}', ['id'=>$m->primaryKey(), 'name'=>$m->string()->notNull(), 'handle'=>$m->string()->notNull(), 'description'=>$m->text(), 'enabled'=>$m->boolean()->notNull()->defaultValue(true), 'sortOrder'=>$m->integer()->notNull()->defaultValue(0), 'maxDepth'=>$m->tinyInteger(), 'cssClass'=>$m->string(), 'htmlAttributes'=>$m->text()->notNull(), 'settings'=>$m->text()->notNull(), 'fieldLayoutId'=>$m->integer()]);
            $m->createTable('{{%menubuilder_items}}', ['id'=>$m->primaryKey(), 'groupId'=>$m->integer()->notNull(), 'parentId'=>$m->integer(), 'type'=>$m->string(20)->notNull(), 'title'=>$m->string()->notNull(), 'handle'=>$m->string(), 'enabled'=>$m->boolean()->notNull()->defaultValue(true), 'sortOrder'=>$m->integer()->notNull()->defaultValue(0), 'clickable'=>$m->boolean()->notNull()->defaultValue(true), 'elementId'=>$m->integer(), 'customUrl'=>$m->text(), 'target'=>$m->string(), 'rel'=>$m->string(), 'cssClass'=>$m->string(), 'htmlId'=>$m->string(), 'htmlAttributes'=>$m->text()->notNull(), 'ariaLabel'=>$m->string(), 'titleAttribute'=>$m->string(), 'icon'=>$m->string(), 'badge'=>$m->string(), 'description'=>$m->text(), 'image'=>$m->integer(), 'featured'=>$m->boolean()->notNull()->defaultValue(false), 'fallbackBehavior'=>$m->string(), 'fallbackUrl'=>$m->text(), 'visibility'=>$m->text()->notNull(), 'metadata'=>$m->text()->notNull(), 'contentId'=>$m->integer()]);
            return;
        }
        $m->createTable('{{%freenav_menus}}', ['id'=>$m->primaryKey(), 'structureId'=>$m->integer(), 'fieldLayoutId'=>$m->integer(), 'name'=>$m->string()->notNull(), 'handle'=>$m->string()->notNull(), 'instructions'=>$m->text(), 'propagationMethod'=>$m->string(), 'maxNodes'=>$m->integer(), 'maxLevels'=>$m->smallInteger(), 'defaultPlacement'=>$m->string(), 'permissions'=>$m->text(), 'sortOrder'=>$m->smallInteger(), 'dateDeleted'=>$m->dateTime()]);
        $m->createTable('{{%freenav_menu_sites}}', ['id'=>$m->primaryKey(), 'menuId'=>$m->integer(), 'siteId'=>$m->integer(), 'enabled'=>$m->boolean()]);
        $columns = ['id'=>$m->integer()->notNull(), 'menuId'=>$m->integer()->notNull(), 'linkedElementId'=>$m->integer(), 'nodeType'=>$m->string(), ($legacy ? 'url' : 'customUrl')=>$m->text(), 'classes'=>$m->string(), 'urlSuffix'=>$m->string(), 'customAttributes'=>$m->text(), 'data'=>$m->text(), 'newWindow'=>$m->boolean(), 'icon'=>$m->string(), 'badge'=>$m->string(), 'visibilityRules'=>$m->text(), 'deletedWithMenu'=>$m->boolean(), 'PRIMARY KEY([[id]])'];
        if ($legacy) $columns['parentId'] = $m->integer();
        $m->createTable('{{%freenav_nodes}}', $columns);
    }

    private static function seed(string $provider, bool $legacy): array
    {
        $db = Craft::$app->getDb();
        $primary = Craft::$app->getSites()->getPrimarySite();
        $secondary = NavigationFixtureFactory::secondarySite();
        if ($provider === 'navigate') {
            $handle = 'navigate' . bin2hex(random_bytes(5));
            $db->createCommand()->insert('{{%navigate_navigations}}', ['handle' => $handle, 'title' => 'Events'])->execute();
            $id = (int)$db->getLastInsertID();

            foreach ([$primary, $secondary] as $site) {
                $db->createCommand()->insert('{{%navigate_nodes}}', [
                    'navId' => $id, 'siteId' => $site->id, 'order' => 1, 'name' => $site->handle, 'type' => 'Url', 'url' => '/events',
                ])->execute();
            }

            return compact('handle', 'primary', 'secondary');
        }

        $entries = NavigationFixtureFactory::entries(4);
        [$parent, $child, $disabled, $linked] = $entries;
        $structure = new Structure(['maxLevels'=>3]);
        Craft::$app->getStructures()->saveStructure($structure);
        Craft::$app->getStructures()->appendToRoot($structure->id, $parent);
        Craft::$app->getStructures()->append($structure->id, $child, $parent);
        Craft::$app->getStructures()->appendToRoot($structure->id, $disabled);
        $db->createCommand()->update('{{%elements}}', ['enabled'=>false], ['id'=>$disabled->id])->execute();
        // These entries stand in for provider node elements. Seed the providers'
        // elements_sites title contract explicitly: a bare Entry fixture in newer
        // Craft versions can have no native title field in its generated layout.
        foreach ([$parent, $child, $disabled] as $index => $sourceNode) {
            $db->createCommand()->update('{{%elements_sites}}',
                ['title' => 'Provider node ' . ($index + 1)],
                ['elementId' => $sourceNode->id],
            )->execute();
        }
        $handle = 'provider' . bin2hex(random_bytes(5));
        if ($provider === 'menu') {
            $menuElement = NavigationFixtureFactory::entries(1)[0];
            $db->createCommand()->insert('{{%menu_menus}}', ['id'=>$menuElement->id, 'structureId'=>$structure->id, 'handle'=>$handle, 'instructions'=>'Menu migration fixture', 'maxLevels'=>3, 'sortOrder'=>1])->execute();
            foreach ([$primary, $secondary] as $site) {
                $db->createCommand()->insert('{{%menu_menus_sites}}', ['menuId'=>$menuElement->id, 'siteId'=>$site->id, 'enabled'=>true])->execute();
            }
            $extra = NavigationFixtureFactory::entries(5);
            foreach ($extra as $entry) {
                Craft::$app->getStructures()->appendToRoot($structure->id, $entry);
            }
            $types = ['custom', 'entry', 'custom', 'passive', 'site', 'dynamic', 'entry', 'dynamic'];
            foreach (array_merge([$parent, $child, $disabled], $extra) as $index => $entry) {
                $db->createCommand()->insert('{{%menu_nodes}}', [
                    'id'=>$entry->id, 'menuId'=>$menuElement->id, 'type'=>$types[$index],
                    'elementId'=>match ($index) { 1 => $linked->id, 4 => $secondary->id, 6 => 999999999, default => null },
                    'url'=>$index === 6 ? '/missing-fallback' : '/provider-' . $index,
                    'classes'=>'provider-class', 'urlSuffix'=>$index === 0 ? '?source=menu' : null,
                    'newWindow'=>true, 'followElement'=>false,
                    'customAttributes'=>json_encode(['rel'=>'nofollow', 'data-source'=>'menu']),
                    'data'=>json_encode($index === 5 ? ['source'=>'entrySection', 'section'=>$linked->getSection()->handle, 'limit'=>4] : ($index === 7 ? ['source'=>'unknown'] : [])),
                ])->execute();
                $db->createCommand()->update('{{%elements_sites}}', ['title'=>'Menu node ' . $index], ['elementId'=>$entry->id, 'siteId'=>$primary->id])->execute();
                $db->createCommand()->update('{{%elements_sites}}', ['title'=>'Translated node ' . $index, 'enabled'=>$index !== 1], ['elementId'=>$entry->id, 'siteId'=>$secondary->id])->execute();
            }
        } elseif ($provider === 'menu-builder') {
            $db->createCommand()->insert('{{%menubuilder_groups}}', [
                'name' => 'Provider menu',
                'handle' => $handle,
                'description' => 'MenuBuilder migration fixture',
                'enabled' => true,
                'sortOrder' => 1,
                'maxDepth' => 3,
                'cssClass' => 'source-menu',
                'htmlAttributes' => json_encode(['data-menu' => 'provider']),
                'settings' => json_encode(['siteIds' => [$primary->id]]),
            ])->execute();
            $menuId = (int)$db->getLastInsertID();
            $itemDefaults = [
                'groupId' => $menuId,
                'handle' => null,
                'enabled' => true,
                'clickable' => true,
                'target' => '_self',
                'rel' => null,
                'cssClass' => 'provider-class',
                'htmlId' => null,
                'htmlAttributes' => json_encode([]),
                'ariaLabel' => null,
                'titleAttribute' => null,
                'icon' => null,
                'badge' => null,
                'description' => null,
                'image' => null,
                'featured' => false,
                'fallbackBehavior' => 'hide',
                'fallbackUrl' => null,
                'visibility' => json_encode([]),
                'metadata' => json_encode([]),
                'contentId' => null,
            ];
            $db->createCommand()->insert('{{%menubuilder_items}}', array_merge($itemDefaults, [
                'parentId' => null,
                'type' => 'url',
                'title' => 'Provider node 1',
                'sortOrder' => 0,
                'elementId' => null,
                'customUrl' => '/provider-0',
                'target' => '_blank',
                'rel' => 'nofollow',
                'htmlId' => 'provider-root',
                'htmlAttributes' => json_encode(['data-source' => 'migration']),
                'ariaLabel' => 'Provider root',
                'visibility' => json_encode([['type' => 'loggedIn']]),
            ]))->execute();
            $rootId = (int)$db->getLastInsertID();
            $db->createCommand()->insert('{{%menubuilder_items}}', array_merge($itemDefaults, [
                'parentId' => $rootId,
                'type' => 'entry',
                'title' => 'Provider node 2',
                'sortOrder' => 0,
                'elementId' => $linked->id,
                'customUrl' => null,
                'target' => '_blank',
            ]))->execute();
            $db->createCommand()->insert('{{%menubuilder_items}}', array_merge($itemDefaults, [
                'parentId' => null,
                'type' => 'url',
                'title' => 'Provider node 3',
                'enabled' => false,
                'sortOrder' => 1,
                'elementId' => null,
                'customUrl' => '/provider-2',
            ]))->execute();
            $db->createCommand()->insert('{{%menubuilder_items}}', array_merge($itemDefaults, [
                'parentId' => null,
                'type' => 'dynamic',
                'title' => 'Provider dynamic',
                'sortOrder' => 2,
                'elementId' => null,
                'customUrl' => null,
                'metadata' => json_encode([
                    'dynamicSource' => [
                        'sourceType' => 'entries',
                        'sourceId' => $linked->sectionId,
                        'limit' => 5,
                        'orderBy' => 'title asc',
                    ],
                    'mobile' => ['visibility' => 'both'],
                ]),
            ]))->execute();
            foreach ([
                ['type' => 'anchor', 'title' => 'Provider anchor', 'handle' => 'details', 'customUrl' => null],
                ['type' => 'url', 'title' => 'Provider heading', 'clickable' => false, 'customUrl' => '/not-clickable'],
                ['type' => 'separator', 'title' => '', 'clickable' => false, 'customUrl' => null],
                ['type' => 'entry', 'title' => 'Provider fallback', 'elementId' => 99999998, 'customUrl' => null, 'fallbackBehavior' => 'fallbackUrl', 'fallbackUrl' => '/fallback'],
                ['type' => 'entry', 'title' => 'Provider hidden', 'elementId' => 99999999, 'customUrl' => null, 'fallbackBehavior' => 'hide'],
            ] as $offset => $item) {
                $db->createCommand()->insert('{{%menubuilder_items}}', array_merge($itemDefaults, [
                    'parentId' => null,
                    'sortOrder' => $offset + 3,
                    'elementId' => null,
                ], $item))->execute();
            }
        } elseif ($provider === 'olivemenus') {
            $db->createCommand()->insert('{{%olivemenus}}', ['name'=>'Provider menu', 'handle'=>$handle, 'site_id'=>$primary->id])->execute();
            $menuId = (int)$db->getLastInsertID();
            // Olivemenus' "Data JSON" field holds one `data-attr : value` pair per line.
            $items = [
                'Provider data' => "data-x : 1\r\ndata-track : nav-main\n data-url : https://example.com/a\nno separator\n",
                'Provider single' => 'data-x : 1',
                'Provider plain' => '',
                'Provider invalid' => ' : no name',
            ];
            $order = 0;
            foreach ($items as $name => $data) {
                $db->createCommand()->insert('{{%olivemenus_items}}', ['menu_id'=>$menuId, 'parent_id'=>0, 'item_order'=>++$order, 'name'=>$name, 'entry_id'=>null, 'custom_url'=>'/provider-' . $order, 'class'=>'', 'class_parent'=>'', 'data_json'=>$data, 'target'=>''])->execute();
            }
        } elseif ($provider === 'tka-navigation') {
            $db->createCommand()->insert('{{%tka_navigations}}', ['id'=>$parent->id, 'handle'=>$handle])->execute();
            $tree = [['type'=>'url','customLabel'=>'Provider root','url'=>'/provider-root','children'=>[['type'=>'anchor','customLabel'=>'Linked child','entryId'=>$linked->id,'anchor'=>'details','newTab'=>true]]]];
            foreach ([$primary, $secondary] as $site) {
                $db->createCommand()->insert('{{%tka_navigations_sites}}', ['elementId'=>$parent->id,'siteId'=>$site->id,'nodes'=>json_encode($tree)])->execute();
            }
        } else {
            $table = $provider === 'navkit' ? 'navkit_menus' : 'freenav_menus';
            $row = ['name'=>'Provider menu','handle'=>$handle,'structureId'=>$structure->id];
            if ($provider === 'navkit') {
                $row['settings'] = json_encode(['propagationMethod'=>'all','maxLevels'=>3]);
            } else {
                $row += ['propagationMethod'=>'all','maxLevels'=>3,'defaultPlacement'=>'end','sortOrder'=>1];
            }
            $db->createCommand()->insert('{{%' . $table . '}}', $row)->execute();
            $menuId = (int)$db->getLastInsertID();
            if ($provider === 'free-nav') {
                foreach ([$primary,$secondary] as $site) {
                    $db->createCommand()->insert('{{%freenav_menu_sites}}', ['menuId'=>$menuId,'siteId'=>$site->id,'enabled'=>true])->execute();
                }
            }
            foreach ([$parent,$child,$disabled] as $index=>$element) {
                $isLinked = $index === 1;
                $node = ['id'=>$element->id,'menuId'=>$menuId,'linkedElementId'=>$isLinked ? $linked->id : null,'classes'=>'provider-class','data'=>json_encode(['source'=>'fixture'])];
                if ($provider === 'navkit') {
                    $node += ['type'=>$isLinked?'entry':'url','url'=>$isLinked?null:'/provider-' . $index,'linkedSiteId'=>$secondary->id,'target'=>'_blank','rel'=>'nofollow'];
                } else {
                    $node += ['nodeType'=>$isLinked?'entry':'custom',($legacy?'url':'customUrl')=>$isLinked?null:'/provider-' . $index,'urlSuffix'=>'?source=migration','newWindow'=>true,'customAttributes'=>json_encode([['attribute'=>'rel','value'=>'nofollow']])];
                    // Historical FreeNav parentId was unused/null; hierarchy lives in Craft.
                    if ($legacy) $node['parentId'] = null;
                }
                $db->createCommand()->insert('{{%' . ($provider === 'navkit' ? 'navkit_nodes' : 'freenav_nodes') . '}}', $node)->execute();
            }
        }
        return compact('handle','primary','secondary','linked','parent','child');
    }
}
