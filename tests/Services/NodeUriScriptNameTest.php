<?php

declare(strict_types=1);

use craft\helpers\Gql as CraftGql;
use craft\helpers\UrlHelper;
use Tests\Support\Fixtures\NavigationFixtureFactory as F;
use Tests\Support\WebRequestSimulator;
use verbb\navigation\elements\Node;
use verbb\navigation\models\MenuSettings;

afterEach(function(): void {
    Craft::$app->getGql()->setActiveSchema(null);
});

/**
 * Runs a callback in a front-end request with or without Craft's script name in URLs, plus any
 * other general config overrides. The request simulator turns script names off and restores that
 * setting afterwards; the other overrides are restored here.
 */
function nodeUriRequest(bool $scriptName, callable $callback, array $config = []): mixed
{
    return WebRequestSimulator::withAbsoluteUrl(Craft::$app->getSites()->getPrimarySite()->getBaseUrl(), function() use ($scriptName, $callback, $config) {
        $generalConfig = Craft::$app->getConfig()->getGeneral();
        $generalConfig->omitScriptNameInUrls = !$scriptName;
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
    });
}

/**
 * The nodeUri the code gave before this fix: the node's URL with `UrlHelper::siteUrl('')` removed.
 */
function nodeUrisBeforeFix(MenuSettings $menu): array
{
    $uris = [];

    foreach (Node::find()->menuId($menu->id)->all() as $node) {
        $uris[$node->title] = str_replace(UrlHelper::siteUrl('', null, null, $node->siteId), '', (string)$node->getUrl());
    }

    return $uris;
}

function nodeUriSuffixed(Node $node, string $title, ?string $suffix = null): Node
{
    $node->title = $title;
    $node->urlSuffix = $suffix;

    expect(Craft::$app->getElements()->saveElement($node))->toBeTrue();

    return $node;
}

function nodeUriMenu(): array
{
    $menu = F::menu();
    $section = F::entrySection();
    [$about, $cafe] = F::entries(2, $section);

    // Craft encodes the `p` parameter, so a non-ASCII URI shows whether it is decoded again.
    $cafe->slug = 'café-menu';
    expect(Craft::$app->getElements()->saveElement($cafe))->toBeTrue();

    nodeUriSuffixed(F::entryNode($menu, $about), 'About');
    nodeUriSuffixed(F::entryNode($menu, $about), 'About anchor', '#team');
    nodeUriSuffixed(F::entryNode($menu, $about), 'About query', '?ref=nav');
    nodeUriSuffixed(F::entryNode($menu, $cafe), 'Cafe');
    nodeUriSuffixed(F::customNode($menu, 'Contact', '/pages/contact'), 'Contact');

    return [$menu, $about->uri, $cafe->uri, $section];
}

function nodeUris(MenuSettings $menu): array
{
    $uris = [];

    foreach (Node::find()->menuId($menu->id)->all() as $node) {
        $uris[$node->title] = $node->getNodeUri();
    }

    return $uris;
}

it('removes the script name and path parameter from nodeUri', function() {
    [$menu, $aboutUri, $cafeUri] = nodeUriMenu();
    expect($cafeUri)->toContain('café-menu');

    $uris = nodeUriRequest(true, function() use ($menu) {
        expect(Node::find()->menuId($menu->id)->title('About')->one()->getUrl())->toContain('.php?p=');

        return nodeUris($menu);
    });

    expect($uris['About'])->toBe($aboutUri);
    expect($uris['About anchor'])->toBe($aboutUri . '#team');
    expect($uris['About query'])->toBe($aboutUri . '?ref=nav');
    expect($uris['Cafe'])->toBe($cafeUri);
    expect($uris['Contact'])->toBe('/pages/contact');
});

it('keeps nodeUri unchanged with pretty URLs', function() {
    [$menu, $aboutUri, $cafeUri] = nodeUriMenu();

    $uris = nodeUriRequest(false, fn() => nodeUris($menu));

    expect($uris['About'])->toBe($aboutUri);
    expect($uris['About anchor'])->toBe($aboutUri . '#team');
    expect($uris['About query'])->toBe($aboutUri . '?ref=nav');
    expect($uris['Cafe'])->toBe($cafeUri);
    expect($uris['Contact'])->toBe('/pages/contact');
});

it('keeps nodeUri unchanged when Craft uses path info after the script name', function() {
    [$menu, $aboutUri] = nodeUriMenu();

    [$uris, $before, $url] = nodeUriRequest(true, fn() => [
        nodeUris($menu),
        nodeUrisBeforeFix($menu),
        Node::find()->menuId($menu->id)->title('About')->one()->getUrl(),
    ], ['usePathInfo' => true]);

    expect($url)->toContain('.php/' . $aboutUri);
    expect($uris)->toBe($before);
    expect($uris['About'])->toBe('/' . $aboutUri);
    expect($uris['Contact'])->toBe('/pages/contact');
});

it('removes a custom path parameter from nodeUri', function() {
    [$menu, $aboutUri, $cafeUri] = nodeUriMenu();

    [$uris, $url] = nodeUriRequest(true, fn() => [
        nodeUris($menu),
        Node::find()->menuId($menu->id)->title('About')->one()->getUrl(),
    ], ['pathParam' => 'route']);

    expect($url)->toContain('.php?route=' . $aboutUri);
    expect($uris['About'])->toBe($aboutUri);
    expect($uris['About anchor'])->toBe($aboutUri . '#team');
    expect($uris['About query'])->toBe($aboutUri . '?ref=nav');
    expect($uris['Cafe'])->toBe($cafeUri);
    expect($uris['Contact'])->toBe('/pages/contact');
});

it('gives stored and projected nodes for the same entry the same nodeUri in GraphQL', function() {
    $menu = F::menu();
    $section = F::entrySection();
    $entry = F::entries(1, $section)[0];
    nodeUriSuffixed(F::entryNode($menu, $entry), 'Stored');
    F::dynamicSectionNode($menu, $section);

    $result = nodeUriRequest(true, fn() => Craft::$app->getGql()->executeQuery(CraftGql::createFullAccessSchema(), <<<'GQL'
    query($handle: String!) {
      navigationNodes(menuHandle: $handle, level: 1) {
        title
        url
        nodeUri
        children { title url nodeUri }
      }
    }
    GQL, ['handle' => $menu->handle]));

    expect($result['errors'] ?? null)->toBeNull();

    $nodes = $result['data']['navigationNodes'];
    $stored = array_values(array_filter($nodes, fn($node) => $node['title'] === 'Stored'))[0];
    $projected = array_merge(...array_map(fn($node) => $node['children'], $nodes));

    expect($stored['url'])->toContain('.php?p=');
    expect($projected)->toHaveCount(1);
    expect($projected[0]['url'])->toBe($stored['url']);
    expect($stored['nodeUri'])->toBe($entry->uri);
    expect($projected[0]['nodeUri'])->toBe($entry->uri);
});

it('preserves a site URL embedded in a custom link query', function() {
    $menu = F::menu();
    nodeUriRequest(false, function() use ($menu) {
        $base = UrlHelper::siteUrl('');
        $query = '?event=' . $base . 'events';

        foreach (['https://calendar.example.test/add' => 'https://calendar.example.test/add', $base . 'share' => 'share'] as $prefix => $expected) {
            $node = F::customNode($menu, 'Event', $prefix . $query);
            $saved = Node::find()->id($node->id)->one();

            expect($saved->getNodeUri())->toBe($expected . $query);
        }
    });
});
