<?php

declare(strict_types=1);

use Tests\Support\Fixtures\PluginMigrationFixture as Source;
use verbb\navigation\Navigation;
use verbb\navigation\elements\Node;
use verbb\navigation\migrations\plugins\MigrateFromOlivemenus;

it('parses Olivemenus data attributes into custom attributes', function() {
    Source::with('olivemenus', function($f) {
        $result = Navigation::$plugin->createMigrator(MigrateFromOlivemenus::class, ['handle' => $f['handle']])->run();
        expect($result->ok)->toBeTrue(json_encode($result->lines));

        $menu = Navigation::$plugin->getMenus()->getMenuByHandle($f['handle']);
        $nodes = [];

        foreach (Node::find()->menuId($menu->id)->siteId($f['primary']->id)->status(null)->all() as $node) {
            $nodes[$node->title] = $node;
        }

        // Olivemenus reads one `name : value` pair per line and splits on the first colon.
        expect($nodes['Provider data']->customAttributes)->toBe([
            ['attribute' => 'data-x', 'value' => '1'],
            ['attribute' => 'data-track', 'value' => 'nav-main'],
            ['attribute' => 'data-url', 'value' => 'https://example.com/a'],
        ])
            ->and((string)$nodes['Provider data']->getLink())->toContain('data-track="nav-main"')
            ->and($nodes['Provider single']->customAttributes)->toBe([['attribute' => 'data-x', 'value' => '1']])
            ->and($nodes['Provider plain']->customAttributes)->toBe([])
            ->and($nodes['Provider invalid']->customAttributes)->toBe([]);
    });
});
