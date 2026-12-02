<?php

declare(strict_types=1);

use Tests\Support\Fixtures\PluginMigrationFixture as Source;
use verbb\navigation\Navigation;
use verbb\navigation\elements\Node;
use verbb\navigation\migrations\plugins\MigrateFromMenu;
use verbb\navigation\nodetypes\Custom;
use verbb\navigation\nodetypes\Site;

it('keeps Menu node URLs and suffixes on every site', function() {
    Source::with('menu', function($f) {
        $result = Navigation::$plugin->createMigrator(MigrateFromMenu::class, ['handle' => $f['handle']])->run();
        expect($result->ok)->toBeTrue(json_encode($result->lines));

        $menu = Navigation::$plugin->getMenus()->getMenuByHandle($f['handle']);
        $primary = Node::find()->menuId($menu->id)->siteId($f['primary']->id)->status(null)->all();
        $secondary = Node::find()->menuId($menu->id)->siteId($f['secondary']->id)->status(null)->all();
        $siteUrl = rtrim($f['secondary']->getBaseUrl(), '/') . '/';

        // The secondary site has its own titles, so the overrides were applied to these nodes.
        expect($secondary)->toHaveCount(8)
            ->and($secondary[0]->title)->toBe('Translated node 0')
            ->and($secondary[0]->type)->toBe(Custom::class)
            ->and($secondary[0]->getRawUrl())->toBe('/provider-0')
            ->and($secondary[0]->urlSuffix)->toBe('?source=menu')
            ->and($secondary[0]->getUrl())->toBe('/provider-0?source=menu')
            ->and($secondary[2]->getUrl())->toBe('/provider-2')
            ->and($secondary[4]->type)->toBe(Site::class)
            ->and($secondary[4]->urlSuffix)->toBe('/')
            ->and($secondary[4]->getUrl())->toBe($siteUrl)
            ->and($secondary[6]->getUrl())->toBe('/missing-fallback');

        // Every node renders the same URL on both sites, apart from the linked entry, which
        // resolves to its own site's entry.
        foreach ([0, 2, 3, 4, 5, 6, 7] as $index) {
            expect($secondary[$index]->getUrl())->toBe($primary[$index]->getUrl())
                ->and($secondary[$index]->urlSuffix)->toBe($primary[$index]->urlSuffix);
        }
    });
});
