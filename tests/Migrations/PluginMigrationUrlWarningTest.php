<?php

declare(strict_types=1);

use Tests\Support\Fixtures\PluginMigrationFixture as Source;
use verbb\navigation\Navigation;
use verbb\navigation\elements\Node;
use verbb\navigation\helpers\PluginMigrationHelper;
use verbb\navigation\migrations\plugins\MigrateFromFreeNav;
use verbb\navigation\migrations\plugins\MigrateFromMenu;
use verbb\navigation\migrations\plugins\MigrateFromNavkit;
use verbb\navigation\migrations\plugins\MigrateFromOlivemenus;
use verbb\navigation\migrations\plugins\MigrationLine;
use verbb\navigation\nodetypes\Custom;

function urlWarningLines(array $lines): array
{
    return array_values(array_map(
        static fn(MigrationLine $line): string => $line->message,
        array_filter($lines, static fn(MigrationLine $line): bool => $line->level === 'warning' && str_contains($line->message, 'doesn’t expand')),
    ));
}

it('detects environment variables and aliases in migrated URLs', function() {
    $warning = static fn(?string $url): ?string => PluginMigrationHelper::unexpandedUrlWarning(['title' => 'Contact', 'type' => Custom::class, 'url' => $url]);

    expect($warning('$PRIMARY_SITE_URL/contact'))->toContain('Node “Contact” has the URL “$PRIMARY_SITE_URL/contact”')
        ->and($warning('@web/contact'))->not->toBeNull()
        ->and($warning('{@web}/contact'))->not->toBeNull()
        ->and($warning('/contact'))->toBeNull()
        ->and($warning('https://example.com/a@b'))->toBeNull()
        ->and($warning('mailto:team@example.com'))->toBeNull()
        ->and($warning('{site.baseUrl}contact'))->toBeNull()
        ->and($warning(null))->toBeNull();
});

it('warns about environment variable and alias URLs when migrating, and copies them unchanged', function(string $provider, string $class) {
    Source::with($provider, function($f) use ($provider, $class) {
        $table = $provider === 'navkit' ? 'navkit_nodes' : 'freenav_nodes';
        $column = $provider === 'navkit' ? 'url' : 'customUrl';
        $db = Craft::$app->getDb();
        $db->createCommand()->update('{{%' . $table . '}}', [$column => '$PRIMARY_SITE_URL/contact'], ['id' => $f['parent']->id])->execute();

        $result = Navigation::$plugin->createMigrator($class, ['handle' => $f['handle']])->run();
        expect($result->ok)->toBeTrue(json_encode($result->lines));

        $menu = Navigation::$plugin->getMenus()->getMenuByHandle($f['handle']);
        $node = Node::find()->menuId($menu->id)->siteId($f['primary']->id)->status(null)->one();

        expect(urlWarningLines($result->lines))->toHaveCount(1)
            ->and(urlWarningLines($result->lines)[0])->toContain('$PRIMARY_SITE_URL/contact')
            ->and($node->getRawUrl())->toBe('$PRIMARY_SITE_URL/contact');
    });
})->with(['FreeNav' => ['free-nav', MigrateFromFreeNav::class], 'Navkit' => ['navkit', MigrateFromNavkit::class]]);

it('only warns about the URL of Custom URL nodes', function() {
    Source::with('menu', function($f) {
        // Menu keeps a URL on every node type. Only Custom nodes use it.
        $db = Craft::$app->getDb();
        $entryNodeId = (int)(new craft\db\Query())->select('id')->from('{{%menu_nodes}}')->where(['type' => 'entry', 'elementId' => $f['linked']->id])->scalar();
        $customNodeId = (int)(new craft\db\Query())->select('id')->from('{{%menu_nodes}}')->where(['type' => 'custom'])->orderBy(['id' => SORT_ASC])->scalar();
        $db->createCommand()->update('{{%menu_nodes}}', ['url' => '$PRIMARY_SITE_URL/entry-leftover'], ['id' => $entryNodeId])->execute();
        $db->createCommand()->update('{{%menu_nodes}}', ['url' => '$PRIMARY_SITE_URL/custom'], ['id' => $customNodeId])->execute();

        $result = Navigation::$plugin->createMigrator(MigrateFromMenu::class, ['handle' => $f['handle']])->run();
        expect($result->ok)->toBeTrue(json_encode($result->lines));

        $warnings = urlWarningLines($result->lines);
        expect($warnings)->toHaveCount(1)
            ->and($warnings[0])->toContain('$PRIMARY_SITE_URL/custom');
    });
});

it('warns about Olivemenus alias tokens when migrating', function() {
    if (getenv('ENVIRONMENT') !== 'testing') {
        throw new RuntimeException('Migration fixtures require the isolated test environment.');
    }

    $db = Craft::$app->getDb();

    foreach (['olivemenus', 'olivemenus_items'] as $table) {
        if ($db->tableExists('{{%' . $table . '}}')) {
            throw new RuntimeException("Refusing to replace existing source table: $table");
        }
    }

    $m = new class(['db' => $db]) extends craft\db\Migration { public function safeUp(): bool { return true; } };
    $m->compact = true;

    try {
        // Tables from Olivemenus 5.0.1's Install migration, reduced to the columns the migrator reads.
        $m->createTable('{{%olivemenus}}', ['id' => $m->primaryKey(), 'name' => $m->string(255)->notNull()->defaultValue(''), 'handle' => $m->string(255)->notNull()->defaultValue(''), 'site_id' => $m->integer(11)]);
        $m->createTable('{{%olivemenus_items}}', ['id' => $m->primaryKey(), 'menu_id' => $m->integer(11)->notNull(), 'parent_id' => $m->integer(11)->notNull(), 'item_order' => $m->integer(11)->notNull()->defaultValue(0), 'name' => $m->string(255)->notNull()->defaultValue(''), 'entry_id' => $m->integer(11), 'custom_url' => $m->string(255), 'class' => $m->string(255), 'class_parent' => $m->string(255), 'data_json' => $m->string(255), 'target' => $m->string(255)]);
        $handle = 'olive' . bin2hex(random_bytes(5));
        $db->createCommand()->insert('{{%olivemenus}}', ['name' => 'Olive menu', 'handle' => $handle, 'site_id' => Craft::$app->getSites()->getPrimarySite()->id])->execute();
        $menuId = (int)$db->getLastInsertID();

        // Olivemenus replaces `{@alias}` tokens from the `aliases` general config setting.
        foreach (['Olive alias' => '{@web}/contact', 'Olive plain' => '/plain'] as $order => $url) {
            $db->createCommand()->insert('{{%olivemenus_items}}', ['menu_id' => $menuId, 'parent_id' => 0, 'item_order' => 1, 'name' => $order, 'custom_url' => $url, 'class' => '', 'class_parent' => '', 'data_json' => '', 'target' => ''])->execute();
        }

        $result = Navigation::$plugin->createMigrator(MigrateFromOlivemenus::class, ['handle' => $handle])->run();
        expect($result->ok)->toBeTrue(json_encode($result->lines));

        $warnings = urlWarningLines($result->lines);
        expect($warnings)->toHaveCount(1)
            ->and($warnings[0])->toContain('{@web}/contact');
    } finally {
        $m->dropTableIfExists('{{%olivemenus_items}}');
        $m->dropTableIfExists('{{%olivemenus}}');
        $db->getSchema()->refresh();
    }
});
