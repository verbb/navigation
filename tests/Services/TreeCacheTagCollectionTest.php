<?php

declare(strict_types=1);

use Tests\Support\Fixtures\NavigationFixtureFactory as F;
use Tests\Support\WebRequestSimulator as W;
use craft\web\View;
use verbb\navigation\elements\Node;
use verbb\navigation\Navigation;
use verbb\navigation\services\NavigationCache;

function collectNodeReadCacheTags(callable $read): array
{
    $elements = Craft::$app->getElements();
    $elements->startCollectingCacheInfo();

    try {
        $read();
    } finally {
        [$dependency] = $elements->stopCollectingCacheInfo();
    }

    $tags = $dependency?->tags ?? [];
    sort($tags);

    return $tags;
}

function withAutoTreeCache(callable $callback): mixed
{
    $settings = Navigation::$plugin->getSettings();
    $general = Craft::$app->getConfig()->getGeneral();
    $previousMode = $settings->cacheMode;
    $previousTemplateCaching = $general->enableTemplateCaching;
    $settings->cacheMode = NavigationCache::MODE_AUTO;
    $general->enableTemplateCaching = true;

    try {
        return W::withAbsoluteUrl(Craft::$app->getSites()->getPrimarySite()->getBaseUrl(), $callback);
    } finally {
        $settings->cacheMode = $previousMode;
        $general->enableTemplateCaching = $previousTemplateCaching;
    }
}

function renderMenuInTemplateCache(string $handle, string $key): string
{
    return trim(Craft::$app->getView()->renderString(
        "{% cache globally using key '$key' %}{% for node in craft.navigation.nodes('$handle').all() %}[{{ node.title }}]{% endfor %}{% endcache %}",
        [],
        View::TEMPLATE_MODE_SITE,
    ));
}

it('collects the same cache tags from a tree cache hit as from a miss', function() {
    $menu = F::menu();
    F::customNode($menu, 'Probe', '/probe');

    withAutoTreeCache(function() use ($menu) {
        $read = static fn() => Node::find()->menuId($menu->id)->all();

        $miss = collectNodeReadCacheTags($read);
        $hit = collectNodeReadCacheTags($read);

        expect($miss)->toContain('element::' . Node::class . '::*');
        expect($hit)->toBe($miss);
    });
});

it('clears a template cache written from a tree cache hit when a hidden node is enabled', function() {
    $menu = F::menu();
    F::customNode($menu, 'Shown', '/shown');
    $hidden = F::customNode($menu, 'Hidden', '/hidden');
    $hidden = Node::find()->id($hidden->id)->status(null)->one();
    $hidden->enabled = false;
    expect(Craft::$app->getElements()->saveElement($hidden))->toBeTrue();

    withAutoTreeCache(function() use ($menu, $hidden) {
        $render = static fn(string $key): string => renderMenuInTemplateCache($menu->handle, $key);

        // The first render warms the tree cache, so the second template cache is written from a hit.
        $render('tree-cache-miss-' . $menu->handle);
        expect($render('tree-cache-hit-' . $menu->handle))->toBe('[Shown]');

        // Craft's Twig only tags the nodes a template outputs, so this relies on the query's own tags.
        $node = Node::find()->id($hidden->id)->status(null)->one();
        $node->enabled = true;
        expect(Craft::$app->getElements()->saveElement($node))->toBeTrue();

        expect($render('tree-cache-hit-' . $menu->handle))->toBe('[Shown][Hidden]');
    });
});

it('clears a template cache written from the old tree cache during a batched publish', function() {
    $menu = F::menu();
    $node = F::customNode($menu, 'Before', '/probe');

    withAutoTreeCache(function() use ($menu, $node) {
        $key = 'batched-publish-' . $menu->handle;
        $cache = Navigation::$plugin->getNavigationCache();
        expect(renderMenuInTemplateCache($menu->handle, $key))->toBe('[Before]');

        // A builder publish clears the tree cache after its saves, so a render in between reads the old tree.
        $cache->batchInvalidations(function() use ($menu, $node, $key) {
            $saved = Node::find()->id($node->id)->one();
            $saved->title = 'After';
            expect(Craft::$app->getElements()->saveElement($saved))->toBeTrue();

            expect(renderMenuInTemplateCache($menu->handle, $key))->toBe('[Before]');
        });

        expect(renderMenuInTemplateCache($menu->handle, $key))->toBe('[After]');
    });
});

it('clears a template cache when the menu is cleared from the menu cache', function() {
    $menu = F::menu();
    F::customNode($menu, 'Shown', '/shown');

    withAutoTreeCache(function() use ($menu) {
        $key = 'invalidate-by-handle-' . $menu->handle;
        renderMenuInTemplateCache($menu->handle, $key . '-warm');
        renderMenuInTemplateCache($menu->handle, $key);

        Navigation::$plugin->getNavigationCache()->invalidateByHandle($menu->handle);

        expect(Craft::$app->getTemplateCaches()->getTemplateCache($key, true))->toBeNull();
    });
});
