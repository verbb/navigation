<?php

declare(strict_types=1);

use craft\helpers\Gql as CraftGql;
use Tests\Support\Fixtures\NavigationFixtureFactory;

afterEach(function (): void {
    Craft::$app->getGql()->setActiveSchema(null);
});

function nodeCustomLinkAttributesQuery(string $query, array $variables): array
{
    $result = Craft::$app->getGql()->executeQuery(CraftGql::createFullAccessSchema(), $query, $variables);

    if (!empty($result['errors'])) {
        throw new RuntimeException('GraphQL query failed: ' . json_encode($result['errors']));
    }

    return $result['data'];
}

it('returns only the custom attributes link rendering outputs for a stored node', function() {
    $menu = NavigationFixtureFactory::menu();
    $node = NavigationFixtureFactory::customNode($menu, 'Attributed', '/attributed');
    $rows = [
        ['attribute' => 'onmouseover', 'value' => 'alert(1)'],
        ['attribute' => 'href', 'value' => 'javascript:alert(2)'],
        ['attribute' => 'style', 'value' => 'position:fixed'],
        ['attribute' => 'data-track', 'value' => 'about'],
        ['attribute' => 'data-site', 'value' => '{site.handle}'],
        ['attribute' => 'class', 'value' => 'custom-{site.handle}'],
        ['attribute' => 'aria-label', 'value' => ''],
        ['attribute' => 'tabindex', 'value' => '0'],
    ];
    $node->customAttributes = $rows;
    expect(Craft::$app->getElements()->saveElement($node))->toBeTrue();

    $data = nodeCustomLinkAttributesQuery(<<<'GQL'
    query($handle: String!) {
      navigationNodes(menuHandle: $handle) {
        customAttributes { attribute value }
        customLinkAttributes { attribute value }
      }
    }
    GQL, ['handle' => $menu->handle]);

    $siteHandle = Craft::$app->getSites()->getCurrentSite()->handle;
    $result = $data['navigationNodes'][0];

    expect($result['customLinkAttributes'])->toBe([
        ['attribute' => 'data-track', 'value' => 'about'],
        ['attribute' => 'data-site', 'value' => $siteHandle],
        ['attribute' => 'class', 'value' => 'custom-' . $siteHandle],
        ['attribute' => 'tabindex', 'value' => '0'],
    ]);

    // Same names as the Twig link helpers render, in the same order.
    expect(array_column($result['customLinkAttributes'], 'attribute'))->toBe(array_keys($node->getCustomLinkAttributes()));

    // The raw field keeps returning the authored rows unchanged.
    expect($result['customAttributes'])->toBe($rows);
});

it('returns an empty list for nodes without custom attributes', function() {
    $menu = NavigationFixtureFactory::menu();
    NavigationFixtureFactory::customNode($menu, 'Plain', '/plain');

    $data = nodeCustomLinkAttributesQuery(
        'query($handle: String!) { navigationNodes(menuHandle: $handle) { customLinkAttributes { attribute value } } }',
        ['handle' => $menu->handle],
    );

    expect($data['navigationNodes'][0]['customLinkAttributes'])->toBe([]);
});

it('returns an empty list for projected nodes', function() {
    $menu = NavigationFixtureFactory::menu();
    $section = NavigationFixtureFactory::entrySection();
    NavigationFixtureFactory::entries(2, $section);
    $dynamic = NavigationFixtureFactory::dynamicSectionNode($menu, $section);
    $dynamic->customAttributes = [
        ['attribute' => 'data-group', 'value' => 'blog'],
        ['attribute' => 'onclick', 'value' => 'alert(1)'],
    ];
    expect(Craft::$app->getElements()->saveElement($dynamic))->toBeTrue();

    $data = nodeCustomLinkAttributesQuery(<<<'GQL'
    query($handle: String!) {
      navigationNodes(menuHandle: $handle, level: 1, withNodeHierarchy: true) {
        customLinkAttributes { attribute value }
        children {
          isProjected
          customLinkAttributes { attribute value }
        }
      }
    }
    GQL, ['handle' => $menu->handle]);

    $parent = $data['navigationNodes'][0];

    expect($parent['customLinkAttributes'])->toBe([
        ['attribute' => 'data-group', 'value' => 'blog'],
    ]);
    expect($parent['children'])->toHaveCount(2);

    // Projected links render no custom attributes, so the field matches that.
    foreach ($parent['children'] as $child) {
        expect($child['isProjected'])->toBeTrue();
        expect($child['customLinkAttributes'])->toBe([]);
    }
});
