<?php

declare(strict_types=1);

use craft\elements\db\EntryQuery;
use craft\elements\Entry;
use craft\elements\User;
use craft\fieldlayoutelements\CustomField;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\fields\Entries;
use craft\fields\Matrix;
use craft\fields\PlainText;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use Tests\Support\Fixtures\NavigationFixtureFactory as F;
use Tests\Support\Performance\QueryProfiler;
use verbb\navigation\elements\Node;
use verbb\navigation\models\MenuSettings;
use verbb\navigation\Navigation;
use verbb\navigation\services\NavigationCache;

// A Matrix field whose entry type has a title, a plain text field and, when given, an Entries field.
function navigationCacheMatrixField(?Entries $related = null): array
{
    $suffix = uniqid();
    $text = new PlainText(['name' => 'Block text ' . $suffix, 'handle' => 'blockText' . $suffix]);
    expect(Craft::$app->getFields()->saveField($text))->toBeTrue();

    $entryType = new EntryType(['name' => 'Node block ' . $suffix, 'handle' => 'nodeBlock' . $suffix]);
    $entryTypeLayout = new FieldLayout(['type' => Entry::class]);
    $entryTypeTab = new FieldLayoutTab(['name' => 'Content', 'layout' => $entryTypeLayout]);
    $entryTypeTab->setElements(array_values(array_filter([new EntryTitleField(), new CustomField($text), $related ? new CustomField($related) : null])));
    $entryTypeLayout->setTabs([$entryTypeTab]);
    $entryType->setFieldLayout($entryTypeLayout);
    expect(Craft::$app->getEntries()->saveEntryType($entryType))->toBeTrue();

    $matrix = new Matrix(['name' => 'Node blocks ' . $suffix, 'handle' => 'nodeBlocks' . $suffix]);
    $matrix->setEntryTypes([$entryType]);
    expect(Craft::$app->getFields()->saveField($matrix))->toBeTrue();

    return [$matrix, $entryType, $text];
}

function navigationCacheMatrixLayout(MenuSettings $menu, array $fields): void
{
    $layout = $menu->getFieldLayout();
    $layout->setTabs([
        new FieldLayoutTab([
            'layout' => $layout,
            'name' => 'Content',
            'elements' => array_map(fn($field) => ['type' => CustomField::class, 'fieldUid' => $field->uid], $fields),
        ]),
    ]);

    expect(Navigation::$plugin->getMenus()->saveMenu($menu))->toBeTrue();
}

// Saves a node with new blocks, each given as [title, enabled, extra field values].
function navigationCacheMatrixNode(MenuSettings $menu, string $title, Matrix $matrix, EntryType $entryType, PlainText $text, array $blocks, ?Node $parent = null): Node
{
    $node = F::customNode($menu, $title, '/' . strtolower(str_replace(' ', '-', $title)), $parent);
    $entries = [];

    foreach (array_values($blocks) as $i => [$blockTitle, $enabled, $fields]) {
        $entries['new' . ($i + 1)] = [
            'type' => $entryType->handle,
            'title' => $blockTitle,
            'enabled' => $enabled,
            'fields' => [$text->handle => $blockTitle . ' text'] + $fields,
        ];
    }

    $node->setFieldValue($matrix->handle, ['sortOrder' => array_keys($entries), 'entries' => $entries]);
    expect(Craft::$app->getElements()->saveElement($node))->toBeTrue();

    return $node;
}

function navigationCacheMatrixBlockIds(Node $node, Matrix $matrix): array
{
    $node = Node::find()->id($node->id)->siteId($node->siteId)->status(null)->one();

    return $node->getFieldValue($matrix->handle)->status(null)->ids();
}

it('serializes Matrix fields for the cache with the same blocks as a per-node read', function(bool $withRelationField, string $profile) {
    $primary = Craft::$app->getSites()->getPrimarySite();
    $secondary = F::secondarySite();
    $elements = Craft::$app->getElements();
    $section = F::entrySection();
    [$live, $disabled] = F::entries(2, $section);
    $disabled->enabled = false;
    expect($elements->saveElement($disabled))->toBeTrue();

    $related = new Entries(['name' => 'Block related', 'handle' => 'blockRelated' . uniqid(), 'sources' => ['section:' . $section->uid]]);
    expect(Craft::$app->getFields()->saveField($related))->toBeTrue();
    [$matrix, $entryType, $text] = navigationCacheMatrixField($related);

    $menu = F::menu();
    $nodeRelation = new Entries(['name' => 'Node related', 'handle' => 'nodeRelated' . uniqid(), 'sources' => ['section:' . $section->uid]]);
    expect(Craft::$app->getFields()->saveField($nodeRelation))->toBeTrue();
    navigationCacheMatrixLayout($menu, $withRelationField ? [$nodeRelation, $matrix] : [$matrix]);

    // Blocks in a different order from their IDs, with a disabled block and a nested relation field.
    $ordered = navigationCacheMatrixNode($menu, 'Ordered', $matrix, $entryType, $text, [
        ['First', true, []],
        ['Disabled', false, []],
        ['Third', true, [$related->handle => [$disabled->id, $live->id]]],
    ]);
    [$first, $disabledBlock, $third] = navigationCacheMatrixBlockIds($ordered, $matrix);
    $ordered = Node::find()->id($ordered->id)->status(null)->one();
    $ordered->setFieldValue($matrix->handle, ['sortOrder' => [$third, $first, $disabledBlock]]);
    expect($elements->saveElement($ordered))->toBeTrue();

    // A block disabled on the secondary site only.
    $perSite = navigationCacheMatrixNode($menu, 'Per site', $matrix, $entryType, $text, [
        ['Primary only', true, [$related->handle => [$live->id]]],
        ['Both sites', true, []],
    ], $ordered);
    $primaryOnly = Entry::find()->id(navigationCacheMatrixBlockIds($perSite, $matrix)[0])->siteId($primary->id)->status(null)->one();
    $primaryOnly->setEnabledForSite([$primary->id => true, $secondary->id => false]);
    expect($elements->saveElement($primaryOnly))->toBeTrue();

    navigationCacheMatrixNode($menu, 'Empty', $matrix, $entryType, $text, []);

    // A provisional draft that edits a block and adds one, which the canonical node mustn't pick up.
    $drafted = navigationCacheMatrixNode($menu, 'Drafted', $matrix, $entryType, $text, [['Canonical block', true, []]]);
    $draftedBlock = navigationCacheMatrixBlockIds($drafted, $matrix)[0];
    $draft = Craft::$app->getDrafts()->createDraft(Node::find()->id($drafted->id)->status(null)->one(), User::find()->admin()->one()->id, null, null, [], true);
    $draft->setFieldValue($matrix->handle, [
        'sortOrder' => [$draftedBlock, 'new1'],
        'entries' => [
            $draftedBlock => ['type' => $entryType->handle, 'title' => 'Draft edit', 'enabled' => true],
            'new1' => ['type' => $entryType->handle, 'title' => 'Draft only', 'enabled' => true],
        ],
    ]);
    expect($elements->saveElement($draft))->toBeTrue();
    expect(array_map(fn($entry) => $entry->title, Node::find()->drafts()->provisionalDrafts()->draftOf($drafted)->status(null)->one()->getFieldValue($matrix->handle)->all()))
        ->toBe(['Draft edit', 'Draft only']);

    $disabledNode = navigationCacheMatrixNode($menu, 'Disabled node', $matrix, $entryType, $text, [['Disabled node block', true, []]]);
    $disabledNode->enabled = false;
    expect($elements->saveElement($disabledNode))->toBeTrue();

    $cache = Navigation::$plugin->getNavigationCache();

    foreach ([$primary, $secondary] as $site) {
        $fetch = fn(array $with = []) => Node::find()->menuId($menu->id)->siteId($site->id)->status(null)->with($with)->all();

        // What each node serializes to on its own, the per-node path.
        $expected = array_map(fn(Node $node) => $node->getSerializedFieldValues(), $fetch());
        $titles = array_map(fn(array $values) => array_column($values[$matrix->handle], 'title'), $expected);

        expect($titles)->toBe([
            ['Third', 'First'],
            $site->id === $primary->id ? ['Primary only', 'Both sites'] : ['Both sites'],
            [],
            ['Canonical block'],
            ['Disabled node block'],
        ]);
        expect($expected[0][$matrix->handle][$third]['fields'][$related->handle])->toBe([$disabled->id, $live->id]);

        $nodes = $fetch();
        $payload = $cache->exportNodes($nodes, $profile);

        expect(array_column($payload['nodes'], 'fieldValues'))->toBe($expected);

        // The nodes handed back to templates keep their live-only nested entry queries.
        $value = $nodes[0]->getFieldValue($matrix->handle);

        expect($value)->toBeInstanceOf(EntryQuery::class)
            ->and($value->ids())->toBe([$third, $first]);

        // Blocks a caller eager-loaded with its own criteria are serialized as they were loaded.
        $eagerNodes = $fetch([[$matrix->handle, ['status' => null]]]);
        $eagerExpected = array_map(fn(Node $node) => $node->getSerializedFieldValues(), $eagerNodes);

        expect(array_keys($eagerExpected[0][$matrix->handle]))->toBe([$third, $first, $disabledBlock])
            ->and(array_column($cache->exportNodes($eagerNodes, $profile)['nodes'], 'fieldValues'))->toBe($eagerExpected);
    }
})->with([
    'Matrix only' => [false],
    'Matrix and a relation field' => [true],
])->with([
    'standard' => NavigationCache::PROFILE_STANDARD,
    'full' => NavigationCache::PROFILE_FULL,
]);

it('serializes Matrix fields for the cache without a query per node', function(bool $withRelationField) {
    $section = F::entrySection();
    [$entry] = F::entries(1, $section);
    [$matrix, $entryType, $text] = navigationCacheMatrixField();
    $nodeRelation = new Entries(['name' => 'Node related', 'handle' => 'nodeRelated' . uniqid(), 'sources' => ['section:' . $section->uid]]);
    expect(Craft::$app->getFields()->saveField($nodeRelation))->toBeTrue();

    $buildMenu = function(int $count) use ($withRelationField, $nodeRelation, $matrix, $entryType, $text, $entry) {
        $menu = F::menu();
        navigationCacheMatrixLayout($menu, $withRelationField ? [$nodeRelation, $matrix] : [$matrix]);

        for ($i = 0; $i < $count; $i++) {
            // One to three blocks, and every fourth node from the third on has none.
            $blocks = $i % 4 === 2 ? [] : array_map(fn($b) => ["Block {$i}.{$b}", true, []], range(1, $i % 3 + 1));
            $node = navigationCacheMatrixNode($menu, "Item {$i}", $matrix, $entryType, $text, $blocks);

            if ($withRelationField) {
                $node->setFieldValue($nodeRelation->handle, [$entry->id]);
                expect(Craft::$app->getElements()->saveElement($node))->toBeTrue();
            }
        }

        return $menu;
    };

    $small = $buildMenu(2);
    $large = $buildMenu(8);
    $cache = Navigation::$plugin->getNavigationCache();
    $export = fn(array $nodes) => $cache->exportNodes($nodes, NavigationCache::PROFILE_STANDARD);
    $fetch = fn(MenuSettings $menu) => Node::find()->menuId($menu->id)->status(null)->all();

    // Warm Craft's field, entry type and section caches so both exports count only their own queries.
    $export($fetch($small));
    $export($fetch($large));

    $smallNodes = $fetch($small);
    $smallProfile = QueryProfiler::profile(fn() => $export($smallNodes));
    $largeNodes = $fetch($large);
    $payload = null;
    $largeProfile = QueryProfiler::profile(function() use ($export, $largeNodes, &$payload) {
        return $payload = $export($largeNodes);
    });

    $expected = array_map(fn(Node $node) => $node->getSerializedFieldValues(), $fetch($large));

    expect(array_column($payload['nodes'], 'fieldValues'))->toBe($expected)
        ->and(array_sum(array_map(fn(array $values) => count($values[$matrix->handle]), $expected)))->toBe(11);
    expect($largeProfile['queries'])->toBe($smallProfile['queries']);
})->with([
    'Matrix only' => [false],
    'Matrix and a relation field' => [true],
]);
