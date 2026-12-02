<?php

declare(strict_types=1);

use Tests\Support\Fixtures\NavigationFixtureFactory;
use Tests\Support\Performance\QueryProfiler;
use Tests\Support\WebRequestSimulator;
use verbb\navigation\elements\Node;
use verbb\navigation\events\NodeActiveEvent;
use verbb\navigation\Navigation;
use verbb\navigation\services\NavigationCache;
use verbb\navigation\variables\NavigationVariable;
use yii\base\Event;

function activeStateKeyAt(string $handle, string $path): string
{
    $siteUrl = rtrim(Craft::$app->getSites()->getPrimarySite()->getBaseUrl(), '/');

    return WebRequestSimulator::withAbsoluteUrl(
        $siteUrl . $path,
        static fn(): string => (new NavigationVariable())->context($handle)->activeStateKey(),
    );
}

it('gives every page outside the menu the same key', function() {
    $nav = NavigationFixtureFactory::menu();
    NavigationFixtureFactory::customNode($nav, 'About', '/about');
    NavigationFixtureFactory::customNode($nav, 'Contact', '/contact');

    $key = activeStateKeyAt($nav->handle, '/elsewhere');

    expect(activeStateKeyAt($nav->handle, '/somewhere-else'))->toBe($key);
    expect($key)->toBe($nav->handle . ':current=:active=');
});

it('gives each menu page its own key', function() {
    $nav = NavigationFixtureFactory::menu();
    NavigationFixtureFactory::customNode($nav, 'About', '/about');
    NavigationFixtureFactory::customNode($nav, 'Contact', '/contact');

    $about = activeStateKeyAt($nav->handle, '/about');
    $contact = activeStateKeyAt($nav->handle, '/contact');
    $outside = activeStateKeyAt($nav->handle, '/elsewhere');

    expect($about)->not->toBe($contact);
    expect($about)->not->toBe($outside);
    expect($contact)->not->toBe($outside);
});

it('includes ancestors made active by a current child', function() {
    $nav = NavigationFixtureFactory::menu();
    $parent = NavigationFixtureFactory::customNode($nav, 'Parent', '/parent');
    $child = NavigationFixtureFactory::customNode($nav, 'Child', '/parent/child', $parent);

    $active = [(string)$parent->id, (string)$child->id];
    sort($active, SORT_STRING);

    expect(activeStateKeyAt($nav->handle, '/parent/child'))
        ->toBe(sprintf('%s:current=%d:active=%s', $nav->handle, $child->id, implode(',', $active)));
});

it('shares one key across pages under the same path-section node', function() {
    $nav = NavigationFixtureFactory::menu();
    NavigationFixtureFactory::customNode($nav, 'News', '/news');

    $first = activeStateKeyAt($nav->handle, '/news/first-article');

    expect(activeStateKeyAt($nav->handle, '/news/second-article'))->toBe($first);
    expect(activeStateKeyAt($nav->handle, '/news'))->not->toBe($first);
    expect(activeStateKeyAt($nav->handle, '/elsewhere'))->not->toBe($first);
});

it('separates projected dynamic children', function() {
    $nav = NavigationFixtureFactory::menu();
    $section = NavigationFixtureFactory::entrySection();
    $entries = NavigationFixtureFactory::entries(2, $section);
    NavigationFixtureFactory::dynamicSectionNode($nav, $section);

    $first = activeStateKeyAt($nav->handle, '/' . ltrim($entries[0]->uri, '/'));
    $second = activeStateKeyAt($nav->handle, '/' . ltrim($entries[1]->uri, '/'));

    expect($first)->toContain('projected:' . $entries[0]->id);
    expect($first)->not->toBe($second);
});

it('follows EVENT_NODE_ACTIVE overrides', function() {
    $nav = NavigationFixtureFactory::menu();
    $about = NavigationFixtureFactory::customNode($nav, 'About', '/about');

    $handler = static function(NodeActiveEvent $event) use ($about): void {
        if ((int)$event->node->id === (int)$about->id) {
            $event->isActive = true;
        }
    };

    Event::on(Node::class, Node::EVENT_NODE_ACTIVE, $handler);

    try {
        expect(activeStateKeyAt($nav->handle, '/elsewhere'))
            ->toBe(sprintf('%s:current=:active=%d', $nav->handle, $about->id));
    } finally {
        Event::off(Node::class, Node::EVENT_NODE_ACTIVE, $handler);
    }
});

it('computes the key from a warmed tree cache without queries', function() {
    $nav = NavigationFixtureFactory::menu();
    $parent = NavigationFixtureFactory::customNode($nav, 'Parent', '/parent');
    NavigationFixtureFactory::customNode($nav, 'Child', '/parent/child', $parent);

    $settings = Navigation::$plugin->getSettings();
    $previous = $settings->cacheMode;
    $settings->cacheMode = NavigationCache::MODE_AUTO;

    try {
        $fresh = activeStateKeyAt($nav->handle, '/parent/child');
        $cached = null;
        $profile = QueryProfiler::profile(static function() use ($nav, &$cached): void {
            $cached = activeStateKeyAt($nav->handle, '/parent/child');
        });

        expect($cached)->toBe($fresh);
        expect($profile['queries'])->toBe(0);
    } finally {
        $settings->cacheMode = $previous;
    }
});
