<?php

declare(strict_types=1);

use craft\elements\User;
use Tests\Support\Fixtures\NavigationFixtureFactory;
use Tests\Support\WebRequestSimulator;
use verbb\navigation\dynamic\sources\EntrySectionDynamicSource;
use verbb\navigation\helpers\NodeOutputSafety;
use verbb\navigation\nodetypes\Custom;
use verbb\navigation\variables\NavigationVariable;

it('excludes disabled entries from dynamic section projections', function() {
    $nav = NavigationFixtureFactory::menu();
    $section = NavigationFixtureFactory::entrySection();
    $entries = NavigationFixtureFactory::entries(1, $section);
    $entry = $entries[0];

    $entry->enabled = false;
    if (!Craft::$app->getElements()->saveElement($entry)) {
        throw new RuntimeException('Failed disabling entry fixture: ' . json_encode($entry->getErrors()));
    }

    $dynamic = NavigationFixtureFactory::dynamicSectionNode($nav, $section);
    $siteId = (int)Craft::$app->getSites()->getPrimarySite()->id;

    $projected = EntrySectionDynamicSource::getProjectedChildren($dynamic, $siteId);
    expect($projected)->toHaveCount(0);

    $roots = (new NavigationVariable())
        ->nodes(['handle' => $nav->handle])
        ->level(1)
        ->withNodeHierarchy()
        ->all();

    expect($roots)->toHaveCount(1);
    expect($roots[0]->getChildren())->toHaveCount(0);
});

it('includes live entries in dynamic section projections', function() {
    $nav = NavigationFixtureFactory::menu();
    $section = NavigationFixtureFactory::entrySection();
    NavigationFixtureFactory::entries(2, $section);
    $dynamic = NavigationFixtureFactory::dynamicSectionNode($nav, $section);
    $siteId = (int)Craft::$app->getSites()->getPrimarySite()->id;

    expect(EntrySectionDynamicSource::getProjectedChildren($dynamic, $siteId))->toHaveCount(2);
});

it('includes disabled entries when pending projections are opted in', function() {
    $nav = NavigationFixtureFactory::menu();
    $section = NavigationFixtureFactory::entrySection();
    $entries = NavigationFixtureFactory::entries(1, $section);
    $entry = $entries[0];

    $entry->enabled = false;
    if (!Craft::$app->getElements()->saveElement($entry)) {
        throw new RuntimeException('Failed disabling entry fixture: ' . json_encode($entry->getErrors()));
    }

    $dynamic = NavigationFixtureFactory::dynamicSectionNode($nav, $section);
    $siteId = (int)Craft::$app->getSites()->getPrimarySite()->id;
    $dynamicSources = \verbb\navigation\Navigation::$plugin->getDynamicSources();

    expect(EntrySectionDynamicSource::getProjectedChildren($dynamic, $siteId))->toHaveCount(0);

    $dynamicSources->includePendingProjections(true);

    try {
        expect(EntrySectionDynamicSource::getProjectedChildren($dynamic, $siteId))->toHaveCount(1);
    } finally {
        $dynamicSources->includePendingProjections(false);
    }

    $roots = (new NavigationVariable())
        ->nodes(['handle' => $nav->handle])
        ->level(1)
        ->includePendingProjections()
        ->withNodeHierarchy()
        ->all();

    expect($roots)->toHaveCount(1);
    expect($roots[0]->getChildren())->toHaveCount(1);
});

it('does not expose pending projections to tokenless or invalid preview requests', function() {
    $nav = NavigationFixtureFactory::menu();
    $section = NavigationFixtureFactory::entrySection();
    $entry = NavigationFixtureFactory::entries(1, $section)[0];
    $entry->enabled = false;

    expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();
    NavigationFixtureFactory::dynamicSectionNode($nav, $section);

    $previewParam = Craft::$app->getSecurity()->hashData('navigation-preview');
    $expiredToken = Craft::$app->getTokens()->createToken(
        ['preview/preview', []],
        null,
        new DateTime('-1 hour'),
    );
    expect($expiredToken)->toBeString();

    foreach ([
        ['x-craft-preview' => $previewParam],
        ['x-craft-preview' => $previewParam, 'token' => str_repeat('x', 32)],
        ['x-craft-preview' => $previewParam, 'token' => $expiredToken],
    ] as $queryParams) {
        $childCount = WebRequestSimulator::withAbsoluteUrl('https://preview.invalid/', function() use ($nav, $queryParams) {
            Craft::$app->getRequest()->setQueryParams($queryParams);
            $roots = (new NavigationVariable())
                ->nodes(['handle' => $nav->handle])
                ->level(1)
                ->withNodeHierarchy()
                ->all();

            return count($roots[0]->getChildren());
        });

        expect($childCount)->toBe(0);
    }
});

it('includes pending projections for a valid Craft preview token only when the viewer can see them', function(string $viewer, int $expected) {
    $nav = NavigationFixtureFactory::menu();
    $section = NavigationFixtureFactory::entrySection();
    [$disabled, $live] = NavigationFixtureFactory::entries(2, $section);
    $disabled->enabled = false;

    expect(Craft::$app->getElements()->saveElement($disabled))->toBeTrue();
    NavigationFixtureFactory::dynamicSectionNode($nav, $section);

    $previewParam = Craft::$app->getSecurity()->hashData('navigation-preview');
    $token = Craft::$app->getTokens()->createPreviewToken(['preview/preview', []]);
    expect($token)->toBeString();

    $user = Craft::$app->getUser();
    $previousIdentity = $user->getIdentity();
    $identity = match ($viewer) {
        'guest' => null,
        'editor' => User::find()->admin()->one(),
        'member' => new User(['username' => 'navigation-preview-member', 'email' => 'navigation-preview-member@example.test', 'active' => true]),
    };

    if ($viewer === 'member') {
        expect(Craft::$app->getElements()->saveElement($identity, false))->toBeTrue();
    }

    $user->setIdentity($identity);

    try {
        [$automatic, $explicit] = WebRequestSimulator::withAbsoluteUrl('https://preview.invalid/', function() use ($nav, $previewParam, $token) {
            Craft::$app->getRequest()->setQueryParams([
                'x-craft-preview' => $previewParam,
                'token' => $token,
            ]);
            $request = Craft::$app->getRequest();

            expect($request->getIsPreview())->toBeTrue()
                ->and($request->getHadToken())->toBeTrue()
                ->and($request->getToken())->toBe($token);

            $titles = fn(bool $includePending): array => array_map(
                fn($child) => $child->title,
                (new NavigationVariable())
                    ->nodes(['handle' => $nav->handle])
                    ->level(1)
                    ->includePendingProjections($includePending)
                    ->withNodeHierarchy()
                    ->all()[0]
                    ->getChildren()
                    ->all(),
            );

            return [$titles(false), $titles(true)];
        });
    } finally {
        $user->setIdentity($previousIdentity);
    }

    expect($automatic)->toHaveCount($expected)->toContain($live->title);
    // A template that asks for pending items gets them whoever is viewing.
    expect($explicit)->toHaveCount(2);
})->with([
    'guest with a shared link' => ['guest', 1],
    'member without access to the section' => ['member', 1],
    'editor' => ['editor', 2],
]);

it('keeps the previewed element in a shared preview when it is not live', function() {
    $nav = NavigationFixtureFactory::menu();
    $section = NavigationFixtureFactory::entrySection();
    [$previewed, $other] = NavigationFixtureFactory::entries(2, $section);

    foreach ([$previewed, $other] as $entry) {
        $entry->enabled = false;
        expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();
    }

    NavigationFixtureFactory::dynamicSectionNode($nav, $section);

    $elements = Craft::$app->getElements();
    $placeholders = new ReflectionProperty(\craft\services\Elements::class, '_placeholderElements');
    $previousPlaceholders = $placeholders->getValue($elements);
    $previousIdentity = Craft::$app->getUser()->getIdentity();
    Craft::$app->getUser()->setIdentity(null);

    try {
        $elements->setPlaceholderElement($previewed);
        $titles = WebRequestSimulator::withAbsoluteUrl('https://preview.invalid/', function() use ($nav) {
            Craft::$app->getRequest()->setQueryParams([
                'x-craft-preview' => Craft::$app->getSecurity()->hashData('navigation-preview'),
                'token' => Craft::$app->getTokens()->createPreviewToken(['preview/preview', []]),
            ]);

            $roots = (new NavigationVariable())->nodes(['handle' => $nav->handle])->level(1)->withNodeHierarchy()->all();

            return array_map(fn($child) => $child->title, $roots[0]->getChildren()->all());
        });
    } finally {
        $placeholders->setValue($elements, $previousPlaceholders);
        Craft::$app->getUser()->setIdentity($previousIdentity);
    }

    expect($titles)->toBe([$previewed->title]);
});

it('injects projections for nested dynamic nodes in flat hierarchy output', function() {
    $nav = NavigationFixtureFactory::menu();
    $section = NavigationFixtureFactory::entrySection();
    NavigationFixtureFactory::entries(1, $section);

    $root = NavigationFixtureFactory::customNode($nav, 'Root', '/root');
    NavigationFixtureFactory::dynamicSectionNode($nav, $section, $root);

    $flat = (new NavigationVariable())
        ->nodes(['handle' => $nav->handle])
        ->withNodeHierarchy()
        ->all();

    $projected = array_filter(
        $flat,
        static fn(mixed $node): bool => $node instanceof \verbb\navigation\models\ProjectedNode,
    );

    expect($projected)->toHaveCount(1);
});

it('evaluates sandboxed custom URL templates and rejects unsafe schemes', function() {
    $nav = NavigationFixtureFactory::menu();
    $safe = NavigationFixtureFactory::customNode($nav, 'Safe Twig', '{{ 6 * 7 }}');
    $unsafe = NavigationFixtureFactory::customNode($nav, 'Unsafe', 'javascript:alert(1)');

    expect($safe->getUrl())->toBe('42');
    expect($unsafe->getUrl())->toBeNull();

    $unsafe->classes = 'is-active';
    $unsafe->customAttributes = [
        ['attribute' => 'data-x', 'value' => '1'],
        ['attribute' => 'onclick', 'value' => 'alert(1)'],
    ];

    $markup = (string)$unsafe->getLinkAttributes();
    expect($markup)->toContain('data-x="1"');
    expect($markup)->not->toContain('onclick');
    expect(NodeOutputSafety::sanitizeUrl('javascript:alert(1)'))->toBeNull();
    expect($safe->type)->toBe(Custom::class);
});
