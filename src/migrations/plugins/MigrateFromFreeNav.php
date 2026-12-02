<?php
namespace verbb\navigation\migrations\plugins;

use verbb\navigation\helpers\PluginMigrationHelper;
use verbb\navigation\nodetypes\Custom;

use Craft;
use craft\db\Query;
use craft\helpers\Json;

use Throwable;

class MigrateFromFreeNav extends BasePluginMigrator
{
    // Static Methods
    // =========================================================================

    public static function sourceLabel(): string
    {
        return 'FreeNav';
    }

    public static function pluginHandle(): string
    {
        return 'free-nav';
    }

    public static function sourceTable(): string
    {
        return 'freenav_menus';
    }

    public static function getMenus(): array
    {
        if (!PluginMigrationHelper::tableExists('freenav_menus')) {
            return [];
        }

        $menus = (new Query())
            ->select(['handle', 'name'])
            ->from(['{{%freenav_menus}}'])
            ->where(['dateDeleted' => null])
            ->orderBy(['sortOrder' => SORT_ASC, 'id' => SORT_ASC])
            ->all();

        return array_map(static fn(array $menu) => [
            'handle' => (string)$menu['handle'],
            'label' => (string)$menu['name'],
        ], $menus);
    }


    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        if (!PluginMigrationHelper::tableExists('freenav_menus')) {
            $this->error('FreeNav tables not found. Is the plugin installed?');

            return false;
        }

        $menus = (new Query())
            ->select(['*'])
            ->from(['{{%freenav_menus}}'])
            ->where(['dateDeleted' => null])
            ->orderBy(['sortOrder' => SORT_ASC, 'id' => SORT_ASC])
            ->all();

        if ($menus === []) {
            $this->info('No FreeNav menus found to migrate.');

            return true;
        }

        $handleFilter = $this->handlesFilter();

        if ($handleFilter === null) {
            $this->info('Found ' . count($menus) . ' FreeNav menu(s) to migrate.');
        }

        $ok = true;

        foreach ($menus as $menu) {
            if (!$this->matchesHandle($menu['handle'], $handleFilter)) {
                continue;
            }

            $payload = $this->_buildPayload($menu);

            if (!$this->importExportPayload($payload, $menu['name'])) {
                $ok = false;
            }
        }

        return $ok;
    }


    // Private Methods
    // =========================================================================

    private function _buildPayload(array $menu): array
    {
        $siteSettings = (new Query())
            ->select(['*'])
            ->from(['{{%freenav_menu_sites}}'])
            ->where(['menuId' => $menu['id']])
            ->all();

        if ($siteSettings === []) {
            $enabledSites = PluginMigrationHelper::allSitesEnabled();
        } else {
            $enabledSites = [];

            foreach ($siteSettings as $row) {
                $enabledSites[] = [
                    'siteId' => (int)$row['siteId'],
                    'enabled' => (bool)$row['enabled'],
                ];
            }
        }

        $menuData = [
            'name' => $menu['name'],
            'handle' => $menu['handle'],
            'instructions' => $menu['instructions'] ?? null,
            'propagationMethod' => $menu['propagationMethod'] ?? 'all',
            'maxNodes' => $menu['maxNodes'] ?? null,
            'maxLevels' => $menu['maxLevels'] ?? null,
            'defaultPlacement' => $menu['defaultPlacement'] ?? 'end',
            'siteSettings' => PluginMigrationHelper::exportSiteSettings($enabledSites),
        ];

        $nodes = $this->_buildNodeTree((int)$menu['id'], (int)$menu['structureId'], $menuData);

        return PluginMigrationHelper::baseExportPayload($menuData, $nodes);
    }

    private function _buildNodeTree(int $menuId, int $structureId, array $menuData): array
    {
        // FreeNav 5.1.4 renamed url to customUrl; older tables may still use url.
        $urlColumn = Craft::$app->getDb()->columnExists('{{%freenav_nodes}}', 'customUrl') ? 'customUrl' : 'url';

        $rows = (new Query())
            ->select([
                'n.id',
                'n.linkedElementId',
                'n.nodeType',
                'url' => 'n.' . $urlColumn,
                'n.classes',
                'n.urlSuffix',
                'n.customAttributes',
                'n.data',
                'n.newWindow',
                'n.icon',
                'n.badge',
                'n.visibilityRules',
                'e.enabled',
                'se.level',
                'se.lft',
            ])
            ->from(['n' => '{{%freenav_nodes}}'])
            ->innerJoin(['e' => '{{%elements}}'], '[[e.id]] = [[n.id]]')
            ->leftJoin(['se' => '{{%structureelements}}'], [
                'and',
                '[[se.elementId]] = [[n.id]]',
                ['se.structureId' => $structureId],
            ])
            ->where([
                'n.menuId' => $menuId,
                'e.dateDeleted' => null,
            ])
            ->orderBy(['se.lft' => SORT_ASC, 'n.id' => SORT_ASC])
            ->all();

        if ($rows === []) {
            return [];
        }

        $deduped = [];

        foreach ($rows as $row) {
            $deduped[(int)$row['id']] = $row;
        }

        // FreeNav's historical parentId column was never populated. Derive parents before
        // skipping any rows, so a skipped node's children can't attach to its previous sibling.
        $flat = PluginMigrationHelper::attachStructureParents(array_values($deduped));
        $locales = PluginMigrationHelper::loadElementLocales(array_column($flat, 'id'));
        $linkedStatus = PluginMigrationHelper::loadElementLiveStatus(array_column($flat, 'linkedElementId'));
        $skippedIds = [];

        foreach ($flat as $index => $row) {
            // FreeNav nodes keep a title and status per site. Nodes can exist only on a
            // secondary site, such as in menus that don't propagate.
            $content = PluginMigrationHelper::localizedNodeContent(
                $locales[(int)$row['id']] ?? [],
                $menuData['siteSettings'],
                (string)$menuData['propagationMethod'],
                (bool)($row['enabled'] ?? true),
            );

            if (!$content) {
                $nodeLocales = $locales[(int)$row['id']] ?? [];

                if ($nodeLocales !== []) {
                    $title = (string)(reset($nodeLocales)['title'] ?? '');
                    $this->warning("Skipped FreeNav node “{$title}”: it only has content on sites the menu isn’t enabled for.", 1);
                }

                $skippedIds[(int)$row['id']] = true;

                continue;
            }

            $row['title'] = $content['title'];
            $row['enabledForSite'] = $content['enabledForSite'];
            $row['localizedContent'] = $content;
            $flat[$index] = $row;
        }

        $flat = PluginMigrationHelper::removeSkippedRows($flat, $skippedIds);

        foreach ($flat as $row) {
            if (!empty($row['icon']) || !empty($row['badge'])) {
                $this->warning('FreeNav icon/badge fields are not migrated — map them to node custom fields manually.', 1);

                break;
            }
        }

        return PluginMigrationHelper::buildNestedTree($flat, function(array $row) use ($linkedStatus): array {
            $type = PluginMigrationHelper::mapFreeNavNodeType($row['nodeType'] ?? null);

            if (!$type) {
                $this->warning("Unknown FreeNav node type “{$row['nodeType']}”; using Custom URL.", 1);
                $type = Custom::class;
            }

            if (!empty($row['visibilityRules'])) {
                $this->warning('FreeNav visibility rules are stored in node data but not enforced by Navigation.', 1);
            }

            [$linkedElementUid, $linkedElementType] = PluginMigrationHelper::resolveLinkedElement(
                !empty($row['linkedElementId']) ? (int)$row['linkedElementId'] : null,
            );

            $data = [];

            if (!empty($row['data'])) {
                try {
                    $data = Json::decodeIfJson($row['data']) ?? [];
                } catch (Throwable) {
                    $data = [];
                }
            }

            if (!empty($row['visibilityRules'])) {
                $data['migratedFreeNavVisibilityRules'] = $row['visibilityRules'];
            }

            $node = [
                'title' => $row['title'] ?? '',
                'type' => $type,
                'classes' => $row['classes'] ?? null,
                'urlSuffix' => $row['urlSuffix'] ?? null,
                'newWindow' => (bool)($row['newWindow'] ?? false),
                'customAttributes' => PluginMigrationHelper::parseFreeNavCustomAttributes($row['customAttributes'] ?? null),
                'data' => is_array($data) ? $data : [],
                'enabled' => (bool)($row['enabled'] ?? true),
                'enabledForSite' => (bool)$row['enabledForSite'],
            ];

            if ($linkedElementUid && $linkedElementType) {
                $node['linkedElementUid'] = $linkedElementUid;
                $node['linkedElementType'] = $linkedElementType;
            } elseif (!empty($row['url'])) {
                $node['url'] = $row['url'];
            }

            $node['sourceSiteHandle'] = $row['localizedContent']['siteHandle'];
            $node = PluginMigrationHelper::finalizeNode($node, fn(string $warning) => $this->warning($warning, 1));

            // The importer saves each override's URL settings as given, so carry the node's
            // own (after finalizeNode() may have set a fallback URL) to every other site.
            $urlSettings = array_intersect_key($node, array_flip(['url', 'urlSuffix', 'linkedElementSiteHandle']));

            foreach ($row['localizedContent']['siteOverrides'] as $siteHandle => $override) {
                $node['siteOverrides'][$siteHandle] = array_merge($override, $urlSettings);
            }

            return PluginMigrationHelper::applyLinkedElementSiteStatus($node, $linkedStatus[(int)($row['linkedElementId'] ?? 0)] ?? []);
        }, 'id', 'parentId');
    }
}
