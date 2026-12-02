<?php

declare(strict_types=1);

use Tests\Support\Fixtures\NavigationFixtureFactory as F;
use Tests\Support\WebRequestSimulator as W;
use verbb\navigation\elements\Node;
use verbb\navigation\Navigation;
use verbb\navigation\services\NavigationCache;
use yii\caching\TagDependency;

function collectNodeReadCacheTags(callable $read): array
{
    $elements = Craft::$app->getElements();
    $elements->startCollectingCacheInfo();
    $read();
    [$dependency] = $elements->stopCollectingCacheInfo();

    $tags = $dependency?->tags ?? [];
    sort($tags);

    return $tags;
}

function withAutoTreeCache(callable $callback): mixed
{
    $settings = Navigation::$plugin->getSettings();
    $previous = $settings->cacheMode;
    $settings->cacheMode = NavigationCache::MODE_AUTO;

    try {
        return W::withAbsoluteUrl(Craft::$app->getSites()->getPrimarySite()->getBaseUrl(), $callback);
    } finally {
        $settings->cacheMode = $previous;
    }
}

it('collects the same cache tags from a tree cache hit as from a miss', function() {
    $menu = F::menu();
    F::customNode($menu, 'Probe', '/probe');

    withAutoTreeCache(function() use ($menu) {
        $read = static fn() => Node::find()->menuId($menu->id)->all();

        $miss = collectNodeReadCacheTags($read);
        $hit = collectNodeReadCacheTags($read);

        expect($miss)->toContain('element::' . Node::class);
        expect($hit)->toBe($miss);
    });
});

it('invalidates a cache built from a tree cache hit when a node is saved', function() {
    $menu = F::menu();
    $node = F::customNode($menu, 'Before', '/probe');

    withAutoTreeCache(function() use ($menu, $node) {
        $read = static fn() => Node::find()->menuId($menu->id)->all();
        $read();

        $tags = collectNodeReadCacheTags($read);
        $cache = Craft::$app->getCache();
        $cache->set('navigation-test-rendered-menu', 'Before', null, new TagDependency(['tags' => $tags]));

        $node->title = 'After';
        expect(Craft::$app->getElements()->saveElement($node))->toBeTrue();

        expect($cache->get('navigation-test-rendered-menu'))->toBeFalse();
    });
});
