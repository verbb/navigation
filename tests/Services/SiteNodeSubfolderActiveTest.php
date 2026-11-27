<?php

declare(strict_types=1);

use craft\models\Site;
use Tests\Support\Fixtures\NavigationFixtureFactory as F;
use Tests\Support\WebRequestSimulator;
use verbb\navigation\models\MenuSettings;
use verbb\navigation\variables\NavigationVariable;

// A Site node is active for pages on its site. With a root site at `/` and a sibling at `/fr/`,
// pages under `/fr/` belong to the French site even though they also start with the root URL.

function subfolderSite(): Site
{
    $sites = Craft::$app->getSites();

    if ($site = $sites->getSiteByHandle('navigationTestSubfolder')) {
        return $site;
    }

    $primary = $sites->getPrimarySite();
    $site = new Site([
        'groupId' => $primary->groupId,
        'handle' => 'navigationTestSubfolder',
        'language' => 'fr-FR',
        'hasUrls' => true,
    ]);
    $site->setName('Navigation Test Subfolder');
    $site->setBaseUrl(rtrim((string)$primary->getBaseUrl(), '/') . '/fr/');

    expect($sites->saveSite($site))->toBeTrue();
    Craft::$app->getIsMultiSite(true);
    Craft::$app->getIsMultiSite(true, true);

    return $sites->getSiteByHandle('navigationTestSubfolder');
}

function subfolderMenu(): MenuSettings
{
    $menu = F::menu();
    F::siteNode($menu, Craft::$app->getSites()->getPrimarySite());
    F::siteNode($menu, subfolderSite());

    return $menu;
}

function subfolderAt(string $path, callable $callback): mixed
{
    $base = rtrim((string)Craft::$app->getSites()->getPrimarySite()->getBaseUrl(), '/');

    return WebRequestSimulator::withAbsoluteUrl($base . $path, $callback);
}

function subfolderFlags(MenuSettings $menu): array
{
    $flags = [];
    $nodes = (new NavigationVariable())->nodes(['handle' => $menu->handle, 'siteId' => Craft::$app->getSites()->getPrimarySite()->id])->withNodeHierarchy(true)->all();

    foreach ($nodes as $node) {
        $flags[(int)($node->data['siteId'] ?? 0)] = [$node->getCurrent(), $node->getActive()];
    }

    return $flags;
}

it('leaves pages of a subfolder site to that site\'s node', function(string $path, bool $frCurrent) {
    $menu = subfolderMenu();
    $primaryId = Craft::$app->getSites()->getPrimarySite()->id;
    $frId = subfolderSite()->id;

    subfolderAt($path, function() use ($menu, $primaryId, $frId, $frCurrent) {
        $flags = subfolderFlags($menu);

        expect($flags[$primaryId])->toBe([false, false]);
        expect($flags[$frId])->toBe([$frCurrent, true]);

        $active = (new NavigationVariable())->getActiveNode(['handle' => $menu->handle, 'siteId' => $primaryId], true);
        expect((int)($active?->data['siteId'] ?? 0))->toBe($frId);
    });
})->with([
    'subfolder page' => ['/fr/pages/about', false],
    'subfolder home' => ['/fr', true],
    'subfolder home with slash' => ['/fr/', true],
]);

it('keeps the root site node active on its own pages', function() {
    $menu = subfolderMenu();
    $primaryId = Craft::$app->getSites()->getPrimarySite()->id;
    $frId = subfolderSite()->id;

    subfolderAt('/pages/about', function() use ($menu, $primaryId, $frId) {
        $flags = subfolderFlags($menu);

        expect($flags[$primaryId])->toBe([false, true]);
        expect($flags[$frId])->toBe([false, false]);
    });

    // A root page that only starts with the same letters isn't on the subfolder site.
    subfolderAt('/french-guide', function() use ($menu, $primaryId, $frId) {
        $flags = subfolderFlags($menu);

        expect($flags[$primaryId])->toBe([false, true]);
        expect($flags[$frId])->toBe([false, false]);
    });
});

it('keeps a root site node with a URL suffix active for pages under that suffix', function() {
    $menu = F::menu();
    $node = F::siteNode($menu, Craft::$app->getSites()->getPrimarySite());
    $node->urlSuffix = '/shop';
    expect(Craft::$app->getElements()->saveElement($node))->toBeTrue();
    subfolderSite();

    subfolderAt('/shop/shoes', function() use ($menu) {
        expect(array_values(subfolderFlags($menu)))->toBe([[false, true]]);
    });

});

it('keeps a subfolder site node with a URL suffix active for pages under that suffix', function() {
    $menu = F::menu();
    $node = F::siteNode($menu, subfolderSite());
    $node->urlSuffix = '/shop';
    expect(Craft::$app->getElements()->saveElement($node))->toBeTrue();

    subfolderAt('/fr/shop/shoes', function() use ($menu) {
        expect(array_values(subfolderFlags($menu)))->toBe([[false, true]]);
    });

    subfolderAt('/fr/about', function() use ($menu) {
        expect(array_values(subfolderFlags($menu)))->toBe([[false, false]]);
    });
});

it('finds the owning site when Craft adds the script name to generated URLs', function() {
    $menu = subfolderMenu();
    $primaryId = Craft::$app->getSites()->getPrimarySite()->id;
    $frId = subfolderSite()->id;

    subfolderAt('/fr/pages/about', function() use ($menu, $primaryId, $frId) {
        // Craft's default; the request simulator turns it on and restores it afterwards.
        Craft::$app->getConfig()->getGeneral()->omitScriptNameInUrls = false;
        $flags = subfolderFlags($menu);

        expect($flags[$primaryId])->toBe([false, false]);
        expect($flags[$frId])->toBe([false, true]);
    });
});
