<?php

declare(strict_types=1);

use craft\elements\Entry;
use craft\models\Section;
use Tests\Support\Fixtures\NavigationFixtureFactory as F;
use Tests\Support\WebRequestSimulator as W;
use verbb\navigation\base\DynamicSource;
use verbb\navigation\elements\Node;
use verbb\navigation\models\ProjectedNode;
use verbb\navigation\Navigation;
use verbb\navigation\services\NavigationCache;

/** Runs $callback as a front-end request in the given cache mode. */
function projectionCacheRequest(callable $callback, string $mode = NavigationCache::MODE_AUTO): mixed
{
    $settings = Navigation::$plugin->getSettings();
    $previous = $settings->cacheMode;
    $settings->cacheMode = $mode;

    try {
        return W::withAbsoluteUrl(Craft::$app->getSites()->getPrimarySite()->getBaseUrl(), $callback);
    } finally {
        $settings->cacheMode = $previous;
    }
}

/** SQL statements run by $callback, and its result. */
function projectionCacheStatements(callable $callback): array
{
    $logger = Yii::getLogger();
    $db = Craft::$app->getDb();
    $previous = [$logger->flushInterval, $db->enableLogging, $db->enableProfiling];
    $logger->flushInterval = 0;
    $db->enableLogging = true;
    $db->enableProfiling = true;
    $offset = count($logger->getProfiling());

    try {
        $result = $callback();
        $sql = array_values(array_filter(
            array_map(static fn(array $profile): string => (string)$profile['info'], array_slice($logger->getProfiling(), $offset)),
            static fn(string $info): bool => (bool)preg_match('/^\s*SELECT/i', $info),
        ));
    } finally {
        [$logger->flushInterval, $db->enableLogging, $db->enableProfiling] = $previous;
    }

    return [$sql, $result];
}

/** Statements that read entries of the given section, as a projection does. */
function projectionCacheSectionReads(array $sql, Section $section): int
{
    return count(array_filter($sql, static fn(string $statement): bool => str_contains($statement, '`entries`.`sectionId`=' . $section->id)));
}

/** @return ProjectedNode[] */
function projectionCacheChildren(array $nodes): array
{
    return array_values(array_filter($nodes, static fn($node): bool => $node instanceof ProjectedNode));
}

function projectionCacheFixture(array $data = []): array
{
    $section = F::entrySection();
    $entries = F::entries(3, $section);
    $menu = F::menu();
    F::customNode($menu, 'Home', '/');
    $dynamic = F::dynamicSectionNode($menu, $section, null, $data);

    return [$section, $entries, $menu, $dynamic];
}

it('reuses cached projections on later reads', function() {
    [$section, $entries, $menu] = projectionCacheFixture();

    projectionCacheRequest(function() use ($section, $entries, $menu) {
        [$coldSql, $cold] = projectionCacheStatements(fn() => Node::find()->handle($menu->handle)->all());
        [$warmSql, $warm] = projectionCacheStatements(fn() => Node::find()->handle($menu->handle)->all());

        expect(projectionCacheSectionReads($coldSql, $section))->toBeGreaterThan(0);
        expect(projectionCacheSectionReads($warmSql, $section))->toBe(0);

        $titles = fn(array $nodes) => array_map(fn(ProjectedNode $node) => [$node->title, $node->getUrl(), $node->level], projectionCacheChildren($nodes));
        expect($titles($warm))->toBe($titles($cold));
        expect(count(projectionCacheChildren($warm)))->toBe(count($entries));
    });
});

it('also serves level-filtered reads and render() from cached projections', function() {
    [$section, , $menu] = projectionCacheFixture();

    projectionCacheRequest(function() use ($section, $menu) {
        $variable = new verbb\navigation\variables\NavigationVariable();
        $cold = (string)$variable->render($menu->handle);
        [$sql, $warm] = projectionCacheStatements(fn() => (string)$variable->render($menu->handle));

        expect(projectionCacheSectionReads($sql, $section))->toBe(0);
        expect($warm)->toBe($cold);

        [$levelSql] = projectionCacheStatements(function() use ($menu) {
            foreach (Node::find()->handle($menu->handle)->level(1)->all() as $node) {
                $node->getChildren()->all();
            }
        });

        expect(projectionCacheSectionReads($levelSql, $section))->toBe(0);
    });
});

it('loads cached projections’ elements together on first access', function() {
    [, $entries, $menu] = projectionCacheFixture();

    projectionCacheRequest(function() use ($entries, $menu) {
        Node::find()->handle($menu->handle)->all();
        $children = projectionCacheChildren(Node::find()->handle($menu->handle)->all());

        [$sql, $elements] = projectionCacheStatements(fn() => array_map(fn(ProjectedNode $child) => $child->getElement(), $children));

        expect($sql)->toHaveCount(1);
        expect(array_map(fn($element) => $element?->id, $elements))->toEqualCanonicalizing(array_map(fn($entry) => $entry->id, $entries));
    });
});

it('clears cached projections when the source changes', function(string $change) {
    [$section, $entries, $menu] = projectionCacheFixture();
    $read = fn() => projectionCacheRequest(fn() => array_map(fn(ProjectedNode $node) => $node->title, projectionCacheChildren(Node::find()->handle($menu->handle)->all())));
    $read();

    match ($change) {
        'rename' => (function() use ($entries) {
            $entry = Entry::find()->id($entries[0]->id)->one();
            $entry->title = 'Renamed projection';
            expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();
        })(),
        'add' => F::entries(1, $section),
        'disable' => (function() use ($entries) {
            $entry = Entry::find()->id($entries[0]->id)->one();
            $entry->enabled = false;
            expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();
        })(),
        'delete' => expect(Craft::$app->getElements()->deleteElementById($entries[0]->id))->toBeTrue(),
    };

    $titles = $read();

    match ($change) {
        'rename' => expect($titles)->toContain('Renamed projection'),
        'add' => expect($titles)->toHaveCount(4),
        'disable', 'delete' => expect($titles)->toHaveCount(2),
    };
})->with(['rename', 'add', 'disable', 'delete']);

it('clears cached projections when the Dynamic node changes', function() {
    [, , $menu, $dynamic] = projectionCacheFixture();
    $read = fn() => projectionCacheRequest(fn() => projectionCacheChildren(Node::find()->handle($menu->handle)->all()));

    expect($read())->toHaveCount(3);

    $dynamic = Node::find()->id($dynamic->id)->status(null)->one();
    $dynamic->data = array_merge($dynamic->data, ['limit' => 1]);
    expect(Craft::$app->getElements()->saveElement($dynamic))->toBeTrue();

    expect($read())->toHaveCount(1);
});

it('expires cached projections when a pending entry goes live or a projected entry expires', function(string $kind) {
    [$section, $entries, $menu, $dynamic] = projectionCacheFixture();
    $at = (new DateTime())->setTimestamp(intdiv(time(), 60) * 60 + 7200);

    if ($kind === 'pending') {
        $type = Craft::$app->getEntries()->getEntryTypesBySectionId($section->id)[0];
        $entry = new Entry(['sectionId' => $section->id, 'typeId' => $type->id, 'title' => 'Coming soon', 'postDate' => $at]);
        expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();
    } else {
        $entry = Entry::find()->id($entries[0]->id)->one();
        $entry->expiryDate = $at;
        expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();
    }

    $titles = projectionCacheRequest(fn() => array_map(fn(ProjectedNode $node) => $node->title, projectionCacheChildren(Node::find()->handle($menu->handle)->all())));
    expect($titles)->not->toContain('Coming soon');

    // The key includes the request's site and `@web` URLs, so build it in the same request context.
    $payload = projectionCacheRequest(function() use ($dynamic) {
        $dynamic = Node::find()->id($dynamic->id)->one();

        return Craft::$app->getCache()->get(Navigation::$plugin->getNavigationCache()->buildProjectionCacheKey($dynamic, (int)$dynamic->siteId));
    });

    expect($payload)->toBeArray();
    expect(abs($payload['expiresAt'] - $at->getTimestamp()))->toBeLessThanOrEqual(1);
})->with(['pending', 'expiring']);

it('keeps projecting fresh for nodes with a condition, previews and unopted manual reads', function(string $case) {
    $data = $case === 'condition'
        ? ['entryCondition' => ['conditionRules' => [['class' => craft\elements\conditions\SlugConditionRule::class, 'operator' => '!=', 'value' => 'nothing']]]]
        : [];
    [$section, , $menu] = projectionCacheFixture($data);
    $mode = $case === 'manual' ? NavigationCache::MODE_MANUAL : NavigationCache::MODE_AUTO;

    projectionCacheRequest(function() use ($section, $menu, $case) {
        $read = fn() => Node::find()->handle($menu->handle)->includePendingProjections($case === 'preview')->all();
        $read();
        [$sql] = projectionCacheStatements($read);

        expect(projectionCacheSectionReads($sql, $section))->toBeGreaterThan(0);
    }, $mode);
})->with(['condition', 'preview', 'manual']);

it('caches projections for manual reads that opt in', function() {
    [$section, , $menu] = projectionCacheFixture();

    projectionCacheRequest(function() use ($section, $menu) {
        $read = fn() => Node::find()->handle($menu->handle)->withNavigationCache()->all();
        $read();
        [$sql] = projectionCacheStatements($read);

        expect(projectionCacheSectionReads($sql, $section))->toBe(0);
    }, NavigationCache::MODE_MANUAL);
});

it('leaves third-party sources uncached unless they opt in', function() {
    $node = new Node(['data' => []]);

    expect(DynamicSource::canCacheProjections($node))->toBeFalse()
        ->and(DynamicSource::getNextProjectionChangeDate($node, 1))->toBeNull()
        ->and(verbb\navigation\dynamic\sources\EntrySectionDynamicSource::canCacheProjections($node))->toBeTrue()
        ->and(verbb\navigation\dynamic\sources\EntrySectionDynamicSource::canCacheProjections(new Node(['data' => ['entryCondition' => ['conditionRules' => [[]]]]])))->toBeFalse();
});

it('clears cached projections through Craft’s own element cache tags', function() {
    [$section, , $menu] = projectionCacheFixture();

    projectionCacheRequest(function() use ($section, $menu) {
        Node::find()->handle($menu->handle)->all();

        // Clears Craft's element query caches only, not Navigation's section tag.
        Craft::$app->getElements()->invalidateCachesForElementType(Entry::class);

        [$sql] = projectionCacheStatements(fn() => Node::find()->handle($menu->handle)->all());
        expect(projectionCacheSectionReads($sql, $section))->toBeGreaterThan(0);
    });
});

it('follows structure moves in the source', function() {
    $section = F::entrySection();
    $section->type = Section::TYPE_STRUCTURE;
    expect(Craft::$app->getEntries()->saveSection($section))->toBeTrue();
    $section = Craft::$app->getEntries()->getSectionById($section->id);
    $entries = F::entries(3, $section);
    $menu = F::menu();
    F::dynamicSectionNode($menu, $section);
    $read = fn() => projectionCacheRequest(fn() => array_map(fn(ProjectedNode $node) => $node->elementId, projectionCacheChildren(Node::find()->handle($menu->handle)->all())));

    expect($read())->toBe(array_map(fn($entry) => $entry->id, $entries));

    expect(Craft::$app->getStructures()->moveBefore($section->structureId, $entries[2], $entries[0]))->toBeTrue();

    expect($read())->toBe([$entries[2]->id, $entries[0]->id, $entries[1]->id]);
});

it('never caches projections for previewed content', function(string $case) {
    [, $entries, $menu, $dynamic] = projectionCacheFixture();
    $originalElements = Craft::$app->getElements();

    if ($case === 'placeholder') {
        // A preview request swaps a draft into every matching query.
        Craft::$app->set('elements', new craft\services\Elements());
        $preview = Entry::find()->id($entries[0]->id)->one();
        $preview->title = 'Draft title';
        Craft::$app->getElements()->setPlaceholderElement($preview);
    }

    try {
        $titles = projectionCacheRequest(function() use ($menu, $case, $dynamic) {
            if ($case === 'token') {
                $token = Craft::$app->getTokens()->createToken(['templates/render', ['template' => 'index']]);
                Craft::$app->getRequest()->setQueryParams(['token' => $token]);
            }

            $titles = array_map(fn(ProjectedNode $node) => $node->title, projectionCacheChildren(Node::find()->handle($menu->handle)->all()));
            $dynamic = Node::find()->id($dynamic->id)->one();
            $key = Navigation::$plugin->getNavigationCache()->buildProjectionCacheKey($dynamic, (int)$dynamic->siteId);

            return [$titles, Craft::$app->getCache()->get($key)];
        });
    } finally {
        Craft::$app->set('elements', $originalElements);
    }

    [$titles, $payload] = $titles;

    if ($case === 'placeholder') {
        expect($titles)->toContain('Draft title');
    }

    expect($payload)->toBeFalse();

    // The same read without the preview does cache, so the check above can fail.
    projectionCacheRequest(fn() => Node::find()->handle($menu->handle)->all());
    $cached = projectionCacheRequest(function() use ($dynamic) {
        $dynamic = Node::find()->id($dynamic->id)->one();

        return Craft::$app->getCache()->get(Navigation::$plugin->getNavigationCache()->buildProjectionCacheKey($dynamic, (int)$dynamic->siteId));
    });

    expect($cached)->toBeArray();
})->with(['placeholder', 'token']);

it('passes a cached projection’s dependencies to an outer cache', function() {
    [, $entries, $menu] = projectionCacheFixture();
    $expiry = (new DateTime())->setTimestamp(intdiv(time(), 60) * 60 + 3600);
    $entry = Entry::find()->id($entries[0]->id)->one();
    $entry->expiryDate = $expiry;
    expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();

    projectionCacheRequest(function() use ($menu, $expiry) {
        $elements = Craft::$app->getElements();

        foreach (['miss', 'hit'] as $pass) {
            $elements->startCollectingCacheInfo();
            Node::find()->handle($menu->handle)->all();
            [$dependency, $duration] = $elements->stopCollectingCacheInfo();

            expect($dependency?->tags)->toContain('element::' . Entry::class)
                ->and($duration)->toBeLessThanOrEqual($expiry->getTimestamp() - time() + 1);
        }
    });
});

it('only caches projections for sources that extend DynamicSource and opt in', function() {
    yii\base\Event::on(verbb\navigation\services\DynamicSources::class, verbb\navigation\services\DynamicSources::EVENT_REGISTER_DYNAMIC_SOURCES, $register = function($event) {
        $event->providers[] = ProjectionCacheTestProvider::class;
    });

    try {
        $sources = new verbb\navigation\services\DynamicSources();
    } finally {
        yii\base\Event::off(verbb\navigation\services\DynamicSources::class, verbb\navigation\services\DynamicSources::EVENT_REGISTER_DYNAMIC_SOURCES, $register);
    }

    expect($sources->canCacheProjections(new Node(['data' => ['dynamicSource' => 'projectionCacheTest']])))->toBeFalse()
        ->and($sources->canCacheProjections(new Node(['data' => ['dynamicSource' => 'entrySection', 'sectionId' => '1']])))->toBeTrue();
});

/** A provider that implements the interface without extending DynamicSource, as older custom sources do. */
class ProjectionCacheTestProvider implements verbb\navigation\base\DynamicSourceProvider
{
    public static function handle(): string { return 'projectionCacheTest'; }
    public static function displayName(): string { return 'Projection cache test'; }
    public static function elementType(): string { return Entry::class; }
    public static function getAddNodeSchema(array $context): array { return []; }
    public static function getAddNodeDefaultData(): array { return []; }
    public static function renderSlideoutHtml(Node $node): string { return ''; }
    public static function applyPostData(Node $node): void {}
    public static function validateNode(Node $node): bool { return true; }
    public static function getDefaultTitle(Node $node): ?string { return null; }
    public static function getTypeLabel(Node $node): ?string { return null; }
    public static function getProjectedChildren(Node $parent, int $siteId): array { return []; }
    public static function getCacheTags(Node $node): array { return []; }
    public static function getCacheTagsForProjectedElement(craft\base\ElementInterface $element): array { return []; }
    public static function shouldDeleteNodeOnSourceDelete(Node $node, string $sourceType, int $sourceId): bool { return false; }
}

it('projects on every read when Dynamic node caching is turned off', function() {
    [$section, , $menu] = projectionCacheFixture();
    $settings = Navigation::$plugin->getSettings();
    $previous = $settings->cacheProjectedChildren;
    $settings->cacheProjectedChildren = false;

    try {
        projectionCacheRequest(function() use ($section, $menu) {
            Node::find()->handle($menu->handle)->all();
            [$sql] = projectionCacheStatements(fn() => Node::find()->handle($menu->handle)->all());

            expect(projectionCacheSectionReads($sql, $section))->toBeGreaterThan(0);
        });
    } finally {
        $settings->cacheProjectedChildren = $previous;
    }
});

it('keeps cached projections separate for each request host', function() {
    [, , , $dynamic] = projectionCacheFixture();
    $cache = Navigation::$plugin->getNavigationCache();
    $dynamic = Node::find()->id($dynamic->id)->one();
    $previous = Craft::getAlias('@web', false);

    try {
        // Sites and volumes whose URLs use `@web` follow the host of the request.
        Craft::setAlias('@web', 'https://first-host.test');
        $first = $cache->buildProjectionCacheKey($dynamic, (int)$dynamic->siteId);
        Craft::setAlias('@web', 'https://second-host.test');
        $second = $cache->buildProjectionCacheKey($dynamic, (int)$dynamic->siteId);
    } finally {
        Craft::setAlias('@web', $previous ?: null);
    }

    expect($first)->not->toBe($second);
});
