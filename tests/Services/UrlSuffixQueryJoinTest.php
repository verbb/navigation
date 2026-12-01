<?php

declare(strict_types=1);

use Tests\Support\Fixtures\NavigationFixtureFactory as F;
use Tests\Support\WebRequestSimulator;
use verbb\navigation\elements\Node;
use verbb\navigation\models\MenuSettings;

function urlSuffixQuerySave(Node $node, string $suffix): void
{
    $node->urlSuffix = $suffix;

    expect(Craft::$app->getElements()->saveElement($node))->toBeTrue();
}

/**
 * Reads each node's URL, keyed by title, in a front-end request with or without Craft's script
 * name. The request simulator turns script names off and restores the setting afterwards.
 */
function urlSuffixQueryUrls(MenuSettings $menu, bool $scriptName, array $queryParams = []): array
{
    return WebRequestSimulator::withAbsoluteUrl(Craft::$app->getSites()->getPrimarySite()->getBaseUrl(), function() use ($menu, $scriptName, $queryParams) {
        Craft::$app->getConfig()->getGeneral()->omitScriptNameInUrls = !$scriptName;

        if ($queryParams) {
            Craft::$app->getRequest()->setQueryParams($queryParams);
        }

        $urls = [];

        foreach (Node::find()->menuId($menu->id)->all() as $node) {
            $urls[$node->title] = $node->getUrl();

            // The linked entry's own URL in the same request, for comparison.
            if ($node->isElement()) {
                $urls[$node->title . ' entry'] = $node->getElement()->getUrl();
            }
        }

        return $urls;
    });
}

/**
 * Suffixes the fix doesn't touch keep their old output: a URL with a fragment, a path suffix and
 * an empty suffix.
 */
function urlSuffixQueryUnchanged(array $urls): void
{
    expect($urls['FAQ'])->toBe('/pages/faq?x=1#top?ref=nav');
    expect($urls['Shop'])->toBe($urls['Shop entry'] . '/shop');
    expect($urls['Plain'])->toBe($urls['Plain entry']);
}

function urlSuffixQueryMenu(): MenuSettings
{
    $menu = F::menu();
    [$about, $services] = F::entries(2);

    $aboutNode = F::entryNode($menu, $about);
    $aboutNode->title = 'About';
    urlSuffixQuerySave($aboutNode, '?ref=nav');

    $servicesNode = F::entryNode($menu, $services);
    $servicesNode->title = 'Services';
    urlSuffixQuerySave($servicesNode, '#team');

    urlSuffixQuerySave(F::customNode($menu, 'Contact', '/pages/contact'), '?ref=nav');
    urlSuffixQuerySave(F::customNode($menu, 'Search', '/search?q=shoes'), '?ref=nav');
    urlSuffixQuerySave(F::customNode($menu, 'FAQ', '/pages/faq?x=1#top'), '?ref=nav');

    $shopNode = F::entryNode($menu, $about);
    $shopNode->title = 'Shop';
    urlSuffixQuerySave($shopNode, '/shop');

    $plainNode = F::entryNode($menu, $services);
    $plainNode->title = 'Plain';
    urlSuffixQuerySave($plainNode, '');

    return $menu;
}

it('joins a query string suffix with & when Craft shows the script name', function() {
    $urls = urlSuffixQueryUrls(urlSuffixQueryMenu(), true);

    expect($urls['About entry'])->toContain('.php?p=');
    expect($urls['About'])->toBe($urls['About entry'] . '&ref=nav');
    expect($urls['Services'])->toBe($urls['Services entry'] . '#team');
    expect($urls['Contact'])->toBe('/pages/contact?ref=nav');
    expect($urls['Search'])->toBe('/search?q=shoes&ref=nav');
    urlSuffixQueryUnchanged($urls);
});

it('appends a query string suffix unchanged to URLs without a query', function() {
    $urls = urlSuffixQueryUrls(urlSuffixQueryMenu(), false);

    expect($urls['About entry'])->not->toContain('?');
    expect($urls['About'])->toBe($urls['About entry'] . '?ref=nav');
    expect($urls['Services'])->toBe($urls['Services entry'] . '#team');
    expect($urls['Contact'])->toBe('/pages/contact?ref=nav');

    // A Custom URL that already has a query joins the same way on pretty-URL sites. Appending
    // `?ref=nav` used to end up in the `q` value.
    expect($urls['Search'])->toBe('/search?q=shoes&ref=nav');
    urlSuffixQueryUnchanged($urls);
});

it('keeps the preview token intact when a query string suffix follows it', function(bool $scriptName) {
    $menu = urlSuffixQueryMenu();
    $token = Craft::$app->getTokens()->createPreviewToken(['preview/preview', []]);
    expect($token)->toBeString();

    $urls = urlSuffixQueryUrls($menu, $scriptName, ['token' => $token]);

    expect($urls['About entry'])->toEndWith('token=' . $token);
    expect($urls['About'])->toBe($urls['About entry'] . '&ref=nav');
})->with(['script name' => true, 'pretty URLs' => false]);
