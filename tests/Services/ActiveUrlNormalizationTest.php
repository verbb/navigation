<?php

declare(strict_types=1);

use Tests\Support\Fixtures\NavigationFixtureFactory as F;
use Tests\Support\WebRequestSimulator;
use verbb\navigation\models\ProjectedNode;
use verbb\navigation\variables\NavigationVariable;

// The current URL and node URLs must be normalised the same way: query strings and trailing
// slashes don't change the page, and percent-encoding is the same URL as its decoded form.

function activeUrlAt(string $path, callable $callback): mixed
{
    $siteUrl = rtrim(Craft::$app->getSites()->getPrimarySite()->getBaseUrl(), '/');

    return WebRequestSimulator::withAbsoluteUrl(str_starts_with($path, 'http') ? $path : $siteUrl . $path, $callback);
}

function activeUrlFlags(string $handle): array
{
    $flags = [];
    $nodes = (new NavigationVariable())->nodes(['handle' => $handle])->withNodeHierarchy(true)->all();

    foreach ($nodes as $node) {
        $flags[$node->title] = [$node->getCurrent(), $node->getActive()];
    }

    return $flags;
}

function activeUrlActiveTitle(string $handle): ?string
{
    return (new NavigationVariable())->getActiveNode(['handle' => $handle])?->title;
}

it('matches the current page when a query string follows a trailing slash', function(string $path) {
    $menu = F::menu();
    F::customNode($menu, 'About', '/about');

    activeUrlAt($path, function() use ($menu) {
        expect(activeUrlFlags($menu->handle)['About'])->toBe([true, true]);
        expect(activeUrlActiveTitle($menu->handle))->toBe('About');
    });
})->with(['/about', '/about/', '/about?x=1', '/about/?x=1', '/about/?utm_source=a&gclid=b']);

it('keeps the home page current when its URL has a query string', function(string $path) {
    $menu = F::menu();
    F::customNode($menu, 'Home', '/');
    F::entryNode($menu, F::homepageEntry());
    F::customNode($menu, 'About', '/about');

    activeUrlAt($path, function() use ($menu) {
        $flags = activeUrlFlags($menu->handle);

        expect($flags['Home'])->toBe([true, true]);
        expect(array_values(array_filter($flags, fn(array $flag) => $flag === [true, true])))->toHaveCount(2);
        expect($flags['About'])->toBe([false, false]);
    });
})->with(['/', '/?utm_source=x', '/?x=1&y=2']);

it('matches an entry node when a query string follows a trailing slash', function() {
    $menu = F::menu();
    $entry = F::entries(1)[0];
    F::entryNode($menu, $entry);

    activeUrlAt('/' . trim($entry->uri, '/') . '/?ref=newsletter', function() use ($menu, $entry) {
        expect(activeUrlFlags($menu->handle)[$entry->title])->toBe([true, true]);
    });
});

it('matches a projected Dynamic child when a query string follows a trailing slash', function() {
    $menu = F::menu();
    $section = F::entrySection();
    $entries = F::entries(2, $section);
    F::dynamicSectionNode($menu, $section);

    activeUrlAt('/' . trim($entries[1]->uri, '/') . '/?x=1', function() use ($menu, $entries) {
        $active = (new NavigationVariable())->getActiveNode(['handle' => $menu->handle]);

        expect($active)->toBeInstanceOf(ProjectedNode::class);
        expect($active?->elementId)->toBe($entries[1]->id);
    });
});

it('strips a path page trigger when a trailing slash and query string follow it', function() {
    $menu = F::menu();
    F::customNode($menu, 'Section', '/section');
    $general = Craft::$app->getConfig()->getGeneral();
    $trigger = $general->pageTrigger;
    $general->pageTrigger = 'p';

    try {
        activeUrlAt('/section/p2/?sort=asc', function() use ($menu) {
            expect(activeUrlFlags($menu->handle)['Section'])->toBe([true, true]);
        });
    } finally {
        $general->pageTrigger = $trigger;
    }
});

it('matches percent-encoded Custom URLs against the page they point to', function(string $nodeUrl, string $path) {
    $menu = F::menu();
    // An address-bar copy is absolute, on the test site's own domain.
    $siteUrl = rtrim(Craft::$app->getSites()->getPrimarySite()->getBaseUrl(), '/');
    F::customNode($menu, 'Uber', str_replace('__site__', $siteUrl, $nodeUrl));
    F::customNode($menu, 'Other', '/pages/other');

    activeUrlAt($path, function() use ($menu) {
        $flags = activeUrlFlags($menu->handle);

        expect($flags['Uber'])->toBe([true, true]);
        expect($flags['Other'])->toBe([false, false]);
    });
})->with([
    'encoded node, encoded request' => ['/pages/%C3%BCber', '/pages/%C3%BCber'],
    'encoded node, lowercase hex' => ['/pages/%c3%bcber', '/pages/%C3%BCber'],
    'raw node, encoded request' => ['/pages/über', '/pages/%C3%BCber'],
    'absolute encoded node' => ['__site__/pages/%C3%BCber', '/pages/%C3%BCber'],
    'encoded space' => ['/pages/a%20b', '/pages/a+b'],
    'plus as space' => ['/pages/a+b', '/pages/a%20b'],
]);

it('treats a percent-encoded Custom URL as a path section for pages beneath it', function() {
    $menu = F::menu();
    F::customNode($menu, 'Uber', '/pages/%C3%BCber');

    activeUrlAt('/pages/%C3%BCber/team', function() use ($menu) {
        expect(activeUrlFlags($menu->handle)['Uber'])->toBe([false, true]);
    });
});
