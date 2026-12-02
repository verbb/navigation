<?php

declare(strict_types=1);

use craft\db\Table;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use Tests\Support\Fixtures\NavigationFixtureFactory;
use verbb\navigation\elements\Node;
use verbb\navigation\Navigation;

/**
 * Menu reads must examine rows in proportion to the menu, not to every structure on the site.
 *
 * Wall time and query counts on small fixtures cannot see a join that reads other structures'
 * rows. This measures InnoDB handler reads for the same read before and after adding thousands of
 * unrelated structure rows. A scoped read stays flat; an unscoped one grows with the noise.
 */

/** Sum of the session's Handler_read_* counters, which count rows the storage engine touched. */
function scaleShapeHandlerReads(): int
{
    $rows = Craft::$app->getDb()->createCommand(
        "SHOW SESSION STATUS WHERE Variable_name IN ('Handler_read_first','Handler_read_key','Handler_read_last','Handler_read_next','Handler_read_prev','Handler_read_rnd','Handler_read_rnd_next')"
    )->queryAll();

    return array_sum(array_map(static fn(array $row): int => (int)($row['Value'] ?? 0), $rows));
}

/** Rows read by $callback, less the cost of reading the counters themselves. */
function scaleShapeRowsRead(Closure $callback): int
{
    $overheadStart = scaleShapeHandlerReads();
    $overhead = scaleShapeHandlerReads() - $overheadStart;

    $start = scaleShapeHandlerReads();
    $callback();

    return max(0, scaleShapeHandlerReads() - $start - $overhead);
}

/** Adds unrelated structures with $rows elements in total, inside the caller's transaction. */
function scaleShapeAddNoiseStructures(int $structures, int $rows): void
{
    $db = Craft::$app->getDb();
    $now = Db::prepareDateForDb(new DateTime());
    $perStructure = intdiv($rows, $structures);

    for ($s = 0; $s < $structures; $s++) {
        $db->createCommand()->insert(Table::STRUCTURES, ['dateCreated' => $now, 'dateUpdated' => $now, 'uid' => StringHelper::UUID()])->execute();
        $structureId = (int)$db->getLastInsertID();
        $elementRows = [];

        for ($i = 0; $i < $perStructure; $i++) {
            $elementRows[] = ['craft\\elements\\Entry', 1, 0, $now, $now, StringHelper::UUID()];
        }

        $db->createCommand()->batchInsert(Table::ELEMENTS, ['type', 'enabled', 'archived', 'dateCreated', 'dateUpdated', 'uid'], $elementRows)->execute();
        $firstId = (int)$db->getLastInsertID();
        $structureRows = [[$structureId, null, null, 1, ($perStructure + 1) * 2, 0, $now, $now, StringHelper::UUID()]];

        for ($i = 0; $i < $perStructure; $i++) {
            $structureRows[] = [$structureId, $firstId + $i, null, ($i + 1) * 2, ($i + 1) * 2 + 1, 1, $now, $now, StringHelper::UUID()];
        }

        $db->createCommand()->batchInsert(Table::STRUCTUREELEMENTS, ['structureId', 'elementId', 'root', 'lft', 'rgt', 'level', 'dateCreated', 'dateUpdated', 'uid'], $structureRows)->execute();
        $rootId = (int)$db->createCommand('SELECT id FROM {{%structureelements}} WHERE structureId = :s AND elementId IS NULL', [':s' => $structureId])->queryScalar();
        $db->createCommand()->update(Table::STRUCTUREELEMENTS, ['root' => $rootId], ['structureId' => $structureId])->execute();
    }
}

it('keeps menu reads flat as unrelated structures grow', function(string $label, Closure $read) {
    if (Craft::$app->getDb()->driverName !== 'mysql') {
        $this->markTestSkipped('Handler counters are MySQL-specific.');
    }

    $menu = NavigationFixtureFactory::menu();
    NavigationFixtureFactory::wideCustomNodes($menu, 5, 3);
    $siteId = Craft::$app->getSites()->getPrimarySite()->id;

    // Warm memoized menus, schema and site caches so only the read itself is counted.
    $read($menu, $siteId);
    $before = scaleShapeRowsRead(fn() => $read($menu, $siteId));

    $transaction = Craft::$app->getDb()->beginTransaction();

    try {
        scaleShapeAddNoiseStructures(12, 6000);
        $after = scaleShapeRowsRead(fn() => $read($menu, $siteId));
    } finally {
        $transaction->rollBack();
    }

    fwrite(STDERR, sprintf("\n%s rows read: %d before noise, %d after\n", $label, $before, $after));

    // 20 nodes. Allow planner jitter, never growth with the 6,000 unrelated rows.
    expect($after)->toBeLessThanOrEqual((int)ceil($before * 1.2) + 50);
})->with([
    'handle' => ['handle', fn($menu, $siteId) => Node::find()->handle($menu->handle)->siteId($siteId)->all()],
    'menuId' => ['menuId', fn($menu, $siteId) => Node::find()->menuId($menu->id)->siteId($siteId)->all()],
    'level 1 by handle' => ['level1', fn($menu, $siteId) => Node::find()->handle($menu->handle)->siteId($siteId)->level(1)->all()],
    'builder state' => ['builder', fn($menu, $siteId) => Navigation::$plugin->getBuilderState()->getState($menu->id, $siteId)],
    // Without the enabled-menu-site filter, MySQL can drive this from every structure (PR 483's case).
    'menuId level 1, any status' => ['menuIdLevel1AnyStatus', fn($menu, $siteId) => Node::find()->menuId($menu->id)->siteId($siteId)->status(null)->level(1)->all()],
    // No menu criteria: only a join scoped to menu structures keeps this flat.
    'no menu, level 1' => ['noMenuLevel1', fn($menu, $siteId) => Node::find()->siteId($siteId)->level(1)->all()],
]);
