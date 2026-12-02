<?php

declare(strict_types=1);

use Tests\Support\Fixtures\NavigationFixtureFactory;
use Tests\Support\Performance\QueryProfiler;
use Tests\Support\WebRequestSimulator;
use craft\web\View;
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

it('covers nodes below a context narrowed to the top level', function() {
    $nav = NavigationFixtureFactory::menu();
    $parent = NavigationFixtureFactory::customNode($nav, 'Parent', '/parent');
    NavigationFixtureFactory::customNode($nav, 'First', '/parent/first', $parent);
    NavigationFixtureFactory::customNode($nav, 'Second', '/parent/second', $parent);
    $section = NavigationFixtureFactory::entrySection();
    $entries = NavigationFixtureFactory::entries(2, $section);
    NavigationFixtureFactory::dynamicSectionNode($nav, $section);

    $siteUrl = rtrim(Craft::$app->getSites()->getPrimarySite()->getBaseUrl(), '/');
    $keyAt = static fn(string $path): string => WebRequestSimulator::withAbsoluteUrl(
        $siteUrl . $path,
        static fn(): string => (new NavigationVariable())->context($nav->handle, ['level' => 1])->activeStateKey(),
    );

    // A menu that renders level 1 and loops `node.children` highlights these pages differently.
    expect($keyAt('/parent/first'))->not->toBe($keyAt('/parent/second'));
    expect($keyAt('/parent/first'))->toBe(activeStateKeyAt($nav->handle, '/parent/first'));
    expect($keyAt('/' . ltrim($entries[0]->uri, '/')))->not->toBe($keyAt('/' . ltrim($entries[1]->uri, '/')));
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

it('computes the key from warm caches with only the menu settings query', function() {
    $nav = NavigationFixtureFactory::menu();
    $parent = NavigationFixtureFactory::customNode($nav, 'Parent', '/parent');
    NavigationFixtureFactory::customNode($nav, 'Child', '/parent/child', $parent);
    $section = NavigationFixtureFactory::entrySection();
    $entries = NavigationFixtureFactory::entries(3, $section);
    NavigationFixtureFactory::entryNode($nav, $entries[0]);
    NavigationFixtureFactory::dynamicSectionNode($nav, $section);

    $settings = Navigation::$plugin->getSettings();
    $previous = $settings->cacheMode;
    $settings->cacheMode = NavigationCache::MODE_AUTO;

    try {
        foreach (['/parent/child', '/' . ltrim($entries[1]->uri, '/')] as $path) {
            $fresh = activeStateKeyAt($nav->handle, $path);
            $cached = null;
            // Model a new request, which loads the menu settings again.
            Navigation::$plugin->getMenus()->resetCache();
            $profile = QueryProfiler::profile(static function() use ($nav, $path, &$cached): void {
                $cached = activeStateKeyAt($nav->handle, $path);
            });

            expect($cached)->toBe($fresh);
            expect($cached)->not->toBe($nav->handle . ':current=:active=');
            expect($profile['queries'])->toBe(1);
        }
    } finally {
        $settings->cacheMode = $previous;
    }
});

it('caches a rendered menu once per active state with the documented recipe', function() {
    $nav = NavigationFixtureFactory::menu();
    $about = NavigationFixtureFactory::customNode($nav, 'About', '/about');
    NavigationFixtureFactory::customNode($nav, 'News', '/news');

    $settings = Navigation::$plugin->getSettings();
    $general = Craft::$app->getConfig()->getGeneral();
    $previousMode = $settings->cacheMode;
    $previousTemplateCaching = $general->enableTemplateCaching;
    $settings->cacheMode = NavigationCache::MODE_AUTO;
    $general->enableTemplateCaching = true;

    $partial = static fn(string $name): string => sprintf(
        "{%% cache globally using key '%s:' ~ craft.navigation.context('%s').activeStateKey() %%}<%s>{%% for node in craft.navigation.nodes('%s').all() %%}[{{ node.title }}{{ node.active ? '*' }}]{%% endfor %%}{{ craft.app.request.pathInfo }}</%s>{%% endcache %%}",
        $name . '-' . $nav->handle,
        $nav->handle,
        $name,
        $nav->handle,
        $name,
    );
    $render = static fn(string $path, string $name): string => WebRequestSimulator::withAbsoluteUrl(
        rtrim(Craft::$app->getSites()->getPrimarySite()->getBaseUrl(), '/') . $path,
        static fn(): string => trim(Craft::$app->getView()->renderString($partial($name), [], View::TEMPLATE_MODE_SITE)),
    );

    try {
        expect($render('/elsewhere', 'desktop'))->toBe('<desktop>[About][News]elsewhere</desktop>');
        expect($render('/elsewhere', 'mobile'))->toBe('<mobile>[About][News]elsewhere</mobile>');
        expect($render('/about', 'desktop'))->toBe('<desktop>[About*][News]about</desktop>');
        expect($render('/news/first', 'desktop'))->toBe('<desktop>[About][News*]news/first</desktop>');
        // The page path in the output shows this page was served the copy cached for the first article.
        expect($render('/news/second', 'desktop'))->toBe('<desktop>[About][News*]news/first</desktop>');
        expect($render('/other', 'desktop'))->toBe('<desktop>[About][News]elsewhere</desktop>');

        $node = Node::find()->id($about->id)->one();
        $node->title = 'Company';
        expect(Craft::$app->getElements()->saveElement($node))->toBeTrue();

        expect($render('/other', 'desktop'))->toBe('<desktop>[Company][News]other</desktop>');
        expect($render('/about', 'mobile'))->toBe('<mobile>[Company*][News]about</mobile>');
    } finally {
        $settings->cacheMode = $previousMode;
        $general->enableTemplateCaching = $previousTemplateCaching;
    }
});
