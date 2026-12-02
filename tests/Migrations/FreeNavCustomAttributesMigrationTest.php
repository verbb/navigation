<?php

declare(strict_types=1);

use Tests\Support\Fixtures\PluginMigrationFixture as Source;
use verbb\navigation\Navigation;
use verbb\navigation\elements\Node;
use verbb\navigation\migrations\plugins\MigrateFromFreeNav;

it('maps FreeNav key and value attribute rows to Navigation custom attributes', function() {
    Source::with('free-nav', function($f) {
        // FreeNav stores custom attributes as a JSON list of {key, value} rows.
        Craft::$app->getDb()->createCommand()->update('{{%freenav_nodes}}', [
            'customAttributes' => json_encode([
                ['key' => 'data-track', 'value' => 'header'],
                ['key' => 'aria-label', 'value' => 'Provider label'],
                ['key' => '', 'value' => 'ignored'],
                ['value' => 'no key'],
            ]),
        ], ['id' => $f['parent']->id])->execute();

        $result = Navigation::$plugin->createMigrator(MigrateFromFreeNav::class, ['handle' => $f['handle']])->run();
        expect($result->ok)->toBeTrue(json_encode($result->lines));

        $menu = Navigation::$plugin->getMenus()->getMenuByHandle($f['handle']);
        $nodes = Node::find()->menuId($menu->id)->siteId($f['primary']->id)->status(null)->all();

        expect($nodes[0]->customAttributes)->toBe([
            ['attribute' => 'data-track', 'value' => 'header'],
            ['attribute' => 'aria-label', 'value' => 'Provider label'],
        ])
            ->and($nodes[0]->getCustomLinkAttributes())->toMatchArray(['data-track' => 'header', 'aria-label' => 'Provider label'])
            ->and($nodes[0]->getCustomAttributesObject())->toBe(['data-track' => 'header', 'aria-label' => 'Provider label'])
            ->and((string)$nodes[0]->getLink())->toContain('data-track="header"')
            // Rows already in Navigation's shape keep working.
            ->and($nodes[1]->customAttributes)->toBe([['attribute' => 'rel', 'value' => 'nofollow']]);
    });
});

it('ignores stored attribute rows without an attribute name when building the attributes object', function() {
    Source::with('free-nav', function($f) {
        $result = Navigation::$plugin->createMigrator(MigrateFromFreeNav::class, ['handle' => $f['handle']])->run();
        expect($result->ok)->toBeTrue(json_encode($result->lines));

        $menu = Navigation::$plugin->getMenus()->getMenuByHandle($f['handle']);
        $node = Node::find()->menuId($menu->id)->siteId($f['primary']->id)->status(null)->one();

        // Menus migrated before the fix stored FreeNav's {key, value} rows verbatim.
        $node->customAttributes = [
            ['key' => 'data-track', 'value' => 'header'],
            ['attribute' => 'data-kept', 'value' => 'yes'],
        ];

        expect($node->getCustomAttributesObject())->toBe(['data-kept' => 'yes'])
            ->and($node->getCustomLinkAttributes())->toMatchArray(['data-kept' => 'yes'])
            ->and($node->getCustomLinkAttributes())->not->toHaveKey('data-track');
    });
});
