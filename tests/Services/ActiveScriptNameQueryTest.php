<?php

declare(strict_types=1);

use craft\elements\Entry;
use Tests\Support\Fixtures\NavigationFixtureFactory as F;
use Tests\Support\WebRequestSimulator;
use verbb\navigation\elements\Node;
use verbb\navigation\models\MenuSettings;
use verbb\navigation\models\ProjectedNode;
use verbb\navigation\variables\NavigationVariable;

// Query strings don't change the page for active state, on the current URL or on a node's URL.
// Without pretty URLs, Craft's default, the page is the `p` query parameter after the script
// name, so that parameter is matched as the path instead of being dropped with the query.

/**
 * Runs a callback in a front-end request for a URL, with or without Craft's script name in
 * generated URLs. The request simulator turns script names off and restores the setting afterwards.
 */
function activeQueryAt(string $url, bool $scriptName, callable $callback): mixed
{
    $siteUrl = rtrim((string)Craft::$app->getSites()->getPrimarySite()->getBaseUrl(), '/');
    $url = str_starts_with($url, 'http') ? $url : $siteUrl . $url;

    return WebRequestSimulator::withAbsoluteUrl($url, function() use ($scriptName, $callback) {
        Craft::$app->getConfig()->getGeneral()->omitScriptNameInUrls = !$scriptName;

        return $callback();
    });
}

/**
 * An entry's URL as Craft generates it in a request with or without the script name.
 */
function activeQueryEntryUrl(Entry $entry, bool $scriptName): string
{
    return activeQueryAt('/', $scriptName, fn() => (string)Entry::find()->id($entry->id)->status(null)->one()->getUrl());
}

function activeQueryFlags(MenuSettings $menu): array
{
    $flags = [];
    $nodes = (new NavigationVariable())->nodes(['handle' => $menu->handle])->withNodeHierarchy(true)->all();

    foreach ($nodes as $node) {
        $flags[$node->title] = [$node->getCurrent(), $node->getActive()];
    }

    return $flags;
}

function activeQueryActiveTitle(MenuSettings $menu): ?string
{
    return (new NavigationVariable())->getActiveNode(['handle' => $menu->handle])?->title;
}

/**
 * Runs a callback with general config overrides, restored afterwards. The request simulator only
 * restores the script name setting.
 */
function activeQueryWithConfig(array $config, callable $callback): mixed
{
    $generalConfig = Craft::$app->getConfig()->getGeneral();
    $previous = [];

    foreach ($config as $name => $value) {
        $previous[$name] = $generalConfig->$name;
        $generalConfig->$name = $value;
    }

    try {
        return $callback();
    } finally {
        foreach ($previous as $name => $value) {
            $generalConfig->$name = $value;
        }
    }
}

function activeQueryNode(Node $node, string $title, ?string $suffix = null): Node
{
    $node->title = $title;
    $node->urlSuffix = $suffix;

    expect(Craft::$app->getElements()->saveElement($node))->toBeTrue();

    return $node;
}

it('matches element nodes on their own page when Craft shows the script name', function() {
    $menu = F::menu();
    [$about, $services] = F::entries(2);

    // Craft encodes the `p` parameter, so a non-ASCII URI shows whether it is decoded.
    $services->slug = 'café-' . $services->slug;
    expect(Craft::$app->getElements()->saveElement($services))->toBeTrue();

    activeQueryNode(F::customNode($menu, 'Home link', '/'), 'Home link');
    activeQueryNode(F::entryNode($menu, F::homepageEntry()), 'Home entry');
    activeQueryNode(F::entryNode($menu, $about), 'About');
    activeQueryNode(F::entryNode($menu, $services), 'Services');

    $aboutUrl = activeQueryEntryUrl($about, true);
    expect($aboutUrl)->toContain('.php?p=');

    activeQueryAt($aboutUrl, true, function() use ($menu) {
        expect(activeQueryFlags($menu))->toBe([
            'Home link' => [false, false],
            'Home entry' => [false, false],
            'About' => [true, true],
            'Services' => [false, false],
        ]);
        expect(activeQueryActiveTitle($menu))->toBe('About');
    });

    $servicesUrl = activeQueryEntryUrl($services, true);
    expect($servicesUrl)->toContain('caf%C3%A9-');

    activeQueryAt($servicesUrl, true, function() use ($menu) {
        expect(activeQueryActiveTitle($menu))->toBe('Services');
    });

    // The home page, with and without the script name Craft adds to the home entry's URL.
    foreach (['/', activeQueryEntryUrl(F::homepageEntry(), true)] as $homeUrl) {
        activeQueryAt($homeUrl, true, function() use ($menu) {
            expect(activeQueryFlags($menu))->toBe([
                'Home link' => [true, true],
                'Home entry' => [true, true],
                'About' => [false, false],
                'Services' => [false, false],
            ]);
        });
    }
});

it('matches a Custom URL typed with the script name and a query string suffix', function() {
    $menu = F::menu();
    [$about] = F::entries(1);
    $aboutUrl = activeQueryEntryUrl($about, true);
    $typedUrl = parse_url($aboutUrl, PHP_URL_PATH) . '?' . parse_url($aboutUrl, PHP_URL_QUERY);

    activeQueryNode(F::customNode($menu, 'Typed', $typedUrl), 'Typed');
    activeQueryNode(F::entryNode($menu, $about), 'Tracked', '?ref=nav');

    activeQueryAt($aboutUrl . '&utm_source=x', true, function() use ($menu) {
        expect(activeQueryFlags($menu))->toBe([
            'Typed' => [true, true],
            'Tracked' => [true, true],
        ]);
    });
});

it('keeps path sections active beneath an element node when Craft shows the script name', function() {
    $menu = F::menu();
    [$parent] = F::entries(1);
    activeQueryNode(F::entryNode($menu, $parent), 'Parent');
    $pageUrl = str_replace('p=' . $parent->uri, 'p=' . $parent->uri . '/team', activeQueryEntryUrl($parent, true));
    expect($pageUrl)->toEndWith('/team');

    activeQueryAt($pageUrl, true, function() use ($menu) {
        expect(activeQueryFlags($menu)['Parent'])->toBe([false, true]);
    });
});

it('matches a projected Dynamic child when Craft shows the script name', function() {
    $menu = F::menu();
    $section = F::entrySection();
    $entries = F::entries(2, $section);
    F::dynamicSectionNode($menu, $section);

    activeQueryAt(activeQueryEntryUrl($entries[1], true), true, function() use ($menu, $entries) {
        $active = (new NavigationVariable())->getActiveNode(['handle' => $menu->handle]);

        expect($active)->toBeInstanceOf(ProjectedNode::class);
        expect($active?->elementId)->toBe($entries[1]->id);
    });
});

it('ignores the query string of a Custom URL or URL suffix', function(bool $scriptName) {
    $menu = F::menu();
    [$about] = F::entries(1);
    activeQueryNode(F::customNode($menu, 'News', '/pages/services?type=news'), 'News');
    activeQueryNode(F::customNode($menu, 'Events', '/pages/services?type=events'), 'Events');
    activeQueryNode(F::customNode($menu, 'Contact', '/pages/contact'), 'Contact');
    activeQueryNode(F::entryNode($menu, $about), 'Team', '?tab=team');

    // Nodes that differ only by query all highlight on that page.
    foreach (['/pages/services?type=news', '/pages/services', '/pages/services/?type=events'] as $path) {
        activeQueryAt($path, $scriptName, function() use ($menu) {
            $flags = activeQueryFlags($menu);

            expect($flags['News'])->toBe([true, true]);
            expect($flags['Events'])->toBe([true, true]);
            expect($flags['Contact'])->toBe([false, false]);
            expect($flags['Team'])->toBe([false, false]);
        });
    }

    activeQueryAt(activeQueryEntryUrl($about, $scriptName) . ($scriptName ? '&' : '?') . 'tab=team', $scriptName, function() use ($menu) {
        expect(activeQueryFlags($menu)['Team'])->toBe([true, true]);
        expect(activeQueryActiveTitle($menu))->toBe('Team');
    });
})->with(['pretty URLs' => false, 'script name' => true]);

it('ignores a stray path parameter on pretty-URL sites', function() {
    $menu = F::menu();
    activeQueryNode(F::customNode($menu, 'About', '/pages/about'), 'About');

    // A pretty-URL site doesn't route on `p`, so the query is only ignored there.
    activeQueryAt('/pages/about?p=pages/other', false, function() use ($menu) {
        expect(activeQueryFlags($menu)['About'])->toBe([true, true]);
    });
});

it('never matches a Custom URL that is only a query string', function(bool $scriptName) {
    $menu = F::menu();
    activeQueryNode(F::customNode($menu, 'Home link', '/'), 'Home link');
    activeQueryNode(F::customNode($menu, 'Sort', '?sort=asc'), 'Sort');

    // Craft resolves `?sort=asc` against the home page. It wasn't current there before queries were
    // ignored, and still isn't.
    foreach (['/', '/?sort=asc', '/pages/about?sort=asc'] as $path) {
        activeQueryAt($path, $scriptName, function() use ($menu) {
            expect(activeQueryFlags($menu)['Sort'])->toBe([false, false]);
        });
    }

    activeQueryAt('/?sort=asc', $scriptName, function() use ($menu) {
        expect(activeQueryFlags($menu)['Home link'])->toBe([true, true]);
    });
})->with(['pretty URLs' => false, 'script name' => true]);

it('matches on a custom path parameter when Craft shows the script name', function() {
    activeQueryWithConfig(['pathParam' => 'route'], function() {
        $menu = F::menu();
        [$about] = F::entries(1);
        activeQueryNode(F::customNode($menu, 'Home link', '/'), 'Home link');
        activeQueryNode(F::entryNode($menu, $about), 'About');

        $aboutUrl = activeQueryEntryUrl($about, true);
        expect($aboutUrl)->toContain('.php?route=');

        activeQueryAt($aboutUrl, true, function() use ($menu) {
            expect(activeQueryFlags($menu))->toBe([
                'Home link' => [false, false],
                'About' => [true, true],
            ]);
        });
    });
});

it('treats an empty path parameter as the home page when Craft shows the script name', function() {
    $menu = F::menu();
    [$about] = F::entries(1);
    activeQueryNode(F::customNode($menu, 'Home link', '/'), 'Home link');
    activeQueryNode(F::entryNode($menu, F::homepageEntry()), 'Home entry');
    activeQueryNode(F::entryNode($menu, $about), 'About');

    $homeUrl = activeQueryEntryUrl(F::homepageEntry(), true);
    expect($homeUrl)->toEndWith('.php');

    activeQueryAt($homeUrl . '?p=', true, function() use ($menu) {
        expect(activeQueryFlags($menu))->toBe([
            'Home link' => [true, true],
            'Home entry' => [true, true],
            'About' => [false, false],
        ]);
    });
});

it('keeps a fragment URL suffix out of matching when Craft shows the script name', function() {
    $menu = F::menu();
    [$about] = F::entries(1);
    activeQueryNode(F::entryNode($menu, $about), 'About');
    activeQueryNode(F::entryNode($menu, $about), 'Team', '#team');

    $aboutUrl = activeQueryEntryUrl($about, true);

    // A fragment node has never matched, because browsers don't send the fragment. That is kept.
    activeQueryAt($aboutUrl, true, function() use ($menu) {
        expect(activeQueryFlags($menu))->toBe([
            'About' => [true, true],
            'Team' => [false, false],
        ]);
    });
});

it('matches element nodes as before with path info URLs', function() {
    activeQueryWithConfig(['usePathInfo' => true], function() {
        $menu = F::menu();
        [$about, $services] = F::entries(2);
        activeQueryNode(F::entryNode($menu, $about), 'About');
        activeQueryNode(F::entryNode($menu, $services), 'Services');

        $aboutUrl = activeQueryEntryUrl($about, true);
        expect($aboutUrl)->toContain('.php/')->not->toContain('?');

        activeQueryAt($aboutUrl, true, function() use ($menu) {
            expect(activeQueryFlags($menu))->toBe([
                'About' => [true, true],
                'Services' => [false, false],
            ]);
        });
    });
});
