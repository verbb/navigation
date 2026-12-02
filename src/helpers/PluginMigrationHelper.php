<?php
namespace verbb\navigation\helpers;

use verbb\navigation\Navigation;
use verbb\navigation\migrations\plugins\MigrationResult;
use verbb\navigation\models\MenuImportResult;
use verbb\navigation\models\MenuSettings;
use verbb\navigation\models\MenuSiteSettings;
use verbb\navigation\nodetypes\Asset;
use verbb\navigation\nodetypes\Category;
use verbb\navigation\nodetypes\Custom;
use verbb\navigation\nodetypes\Entry;
use verbb\navigation\nodetypes\Passive;
use verbb\navigation\nodetypes\Product;
use verbb\navigation\nodetypes\Site;

use Craft;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\helpers\Json;

use DateTime;

class PluginMigrationHelper
{
    // Static Methods
    // =========================================================================

    public static function tableExists(string $table): bool
    {
        return Craft::$app->getDb()->tableExists($table);
    }

    public static function isPluginInstalled(string $handle): bool
    {
        return Craft::$app->getPlugins()->isPluginInstalled($handle);
    }

    public static function countTableRows(string $table): int
    {
        if (!self::tableExists($table)) {
            return 0;
        }

        return (int)(new Query())->from(['{{%' . $table . '}}'])->count();
    }

    public static function menuHandleExists(string $handle): bool
    {
        return Navigation::$plugin->getMenus()->getMenuByHandle($handle) !== null;
    }

    public static function resolveLinkedElement(?int $elementId, ?string $elementType = null): array
    {
        if (!$elementId) {
            return [null, null];
        }

        $elementClass = self::resolveElementClass($elementType);
        // Identity is shared across sites; a source need not exist in the site
        // currently selected by the migration request.
        $element = Craft::$app->getElements()->getElementById($elementId, $elementClass, '*');

        if (!$element instanceof ElementInterface) {
            return [null, null];
        }

        return [$element->uid, get_class($element)];
    }

    /**
     * Maps short handles (e.g. Navigate's `entry`) or full class names to element classes.
     */
    public static function resolveElementClass(?string $elementType): ?string
    {
        if (!$elementType) {
            return null;
        }

        if (class_exists($elementType)) {
            return $elementType;
        }

        return match (strtolower(trim($elementType))) {
            'entry' => \craft\elements\Entry::class,
            'category' => \craft\elements\Category::class,
            'asset' => \craft\elements\Asset::class,
            'product' => class_exists(\craft\commerce\elements\Product::class)
                ? \craft\commerce\elements\Product::class
                : null,
            default => null,
        };
    }

    public static function mapFreeNavNodeType(?string $nodeType): ?string
    {
        return match ($nodeType) {
            'entry' => Entry::class,
            'category' => Category::class,
            'asset' => Asset::class,
            'product' => class_exists(\craft\commerce\elements\Product::class) ? Product::class : Custom::class,
            'custom' => Custom::class,
            'passive' => Passive::class,
            'site' => Site::class,
            default => null,
        };
    }

    public static function mapNavkitNodeType(?string $type): ?string
    {
        return match (strtolower(trim((string)$type))) {
            'entry' => Entry::class,
            'category' => Category::class,
            'asset' => Asset::class,
            'product' => class_exists(\craft\commerce\elements\Product::class) ? Product::class : Custom::class,
            'url' => Custom::class,
            'passive' => Passive::class,
            default => null,
        };
    }

    /**
     * Navigate stores element links as type `element` with the Craft type in `elementType`.
     * The slideout UI uses capitalized `Url` and `Heading` values.
     */
    public static function resolveNavigateNodeType(?string $type, ?string $elementType = null): ?string
    {
        $type = strtolower(trim((string)$type));

        if ($type === 'element') {
            return self::mapNavigateNodeType($elementType);
        }

        return self::mapNavigateNodeType($type);
    }

    public static function mapNavigateNodeType(?string $type): ?string
    {
        return match (strtolower(trim((string)$type))) {
            'entry' => Entry::class,
            'category' => Category::class,
            'asset' => Asset::class,
            'url' => Custom::class,
            'heading' => Passive::class,
            default => null,
        };
    }

    public static function mapTkaNodeType(?string $type): ?string
    {
        return match ($type) {
            'entry' => Entry::class,
            'url', 'external' => Custom::class,
            'anchor' => Entry::class,
            default => Custom::class,
        };
    }

    /**
     * Derives parentId from Craft nested-set columns on structure-backed rows.
     */
    public static function attachStructureParents(
        array $flat,
        int|string $idKey = 'id',
        int|string $levelKey = 'level',
    ): array {
        usort($flat, static function(array $a, array $b) use ($levelKey): int {
            return ((int)($a['lft'] ?? 0)) <=> ((int)($b['lft'] ?? 0));
        });

        $stack = [];

        foreach ($flat as &$row) {
            $level = (int)($row[$levelKey] ?? 1);

            while ($stack !== [] && $stack[count($stack) - 1]['level'] >= $level) {
                array_pop($stack);
            }

            $row['parentId'] = $stack !== [] ? $stack[count($stack) - 1]['id'] : null;
            $stack[] = [
                'id' => $row[$idKey],
                'level' => $level,
            ];
        }

        unset($row);

        return $flat;
    }

    /**
     * Loads serialized custom field values from a Navkit node element when available.
     */
    public static function loadNavkitNodeFieldValues(int $nodeId, int $siteId): array
    {
        if (!class_exists(\jainilnagar\navkit\elements\Node::class)) {
            return [];
        }

        $node = \jainilnagar\navkit\elements\Node::find()
            ->id($nodeId)
            ->siteId($siteId)
            ->status(null)
            ->one();

        if (!$node) {
            return [];
        }

        return $node->getSerializedFieldValues();
    }

    public static function buildNestedTree(
        array $flat,
        callable $buildNode,
        int|string $idKey = 'id',
        int|string $parentKey = 'parentId',
    ): array {
        $indexed = [];
        $roots = [];

        foreach ($flat as $row) {
            $id = $row[$idKey];
            $indexed[$id] = $buildNode($row);
            $indexed[$id]['children'] = [];
        }

        foreach ($flat as $row) {
            $id = $row[$idKey];
            $parentId = $row[$parentKey] ?? null;

            if ($parentId && isset($indexed[$parentId])) {
                $indexed[$parentId]['children'][] = &$indexed[$id];
            } else {
                $roots[] = &$indexed[$id];
            }
        }

        return $roots;
    }

    /**
     * Olivemenus uses parent_id = 0 for root items.
     */
    public static function buildNestedTreeFromParentId(
        array $flat,
        callable $buildNode,
        int|string $idKey = 'id',
        int|string $parentKey = 'parent_id',
        int $rootParentValue = 0,
    ): array {
        $normalized = array_map(static function(array $row) use ($parentKey, $rootParentValue, $idKey) {
            if (($row[$parentKey] ?? null) == $rootParentValue) {
                $row['parentId'] = null;
            } else {
                $row['parentId'] = $row[$parentKey] ?? null;
            }

            $row['id'] = $row[$idKey];

            return $row;
        }, $flat);

        return self::buildNestedTree($normalized, $buildNode);
    }

    public static function baseExportPayload(array $menuData, array $nodes, ?string $sourceSiteHandle = null): array
    {
        $sourceSiteHandle ??= Craft::$app->getSites()->getPrimarySite()->handle;

        return [
            'exportVersion' => ImportExportHelper::EXPORT_VERSION,
            'exportedAt' => (new DateTime())->format(DateTime::ATOM),
            'sourceSiteHandle' => $sourceSiteHandle,
            'menu' => $menuData,
            'nodes' => $nodes,
        ];
    }

    public static function exportSiteSettings(array $siteSettings): array
    {
        $data = [];

        foreach ($siteSettings as $settings) {
            $siteId = is_array($settings) ? $settings['siteId'] : $settings->siteId;
            $enabled = is_array($settings) ? $settings['enabled'] : $settings->enabled;
            $site = Craft::$app->getSites()->getSiteById($siteId);

            if (!$site) {
                continue;
            }

            $data[$site->handle] = ['enabled' => (bool)$enabled];
        }

        return $data;
    }

    public static function allSitesEnabled(): array
    {
        $settings = [];

        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $settings[] = new MenuSiteSettings([
                'siteId' => (int)$site->id,
                'enabled' => true,
            ]);
        }

        return $settings;
    }

    /**
     * Loads each element's `elements_sites` rows, indexed by element ID and site ID.
     */
    public static function loadElementLocales(array $elementIds): array
    {
        if ($elementIds === []) {
            return [];
        }

        $locales = [];

        $rows = (new Query())
            ->select(['elementId', 'siteId', 'title', 'enabled'])
            ->from(['{{%elements_sites}}'])
            ->where(['elementId' => $elementIds])
            ->all();

        foreach ($rows as $row) {
            $locales[(int)$row['elementId']][(int)$row['siteId']] = $row;
        }

        return $locales;
    }

    /**
     * Element-based source plugins keep each site's node title and status in
     * `elements_sites`. Picks the site to create the node on (the primary site when
     * the node has content there) and returns the other sites' title and status as
     * import overrides.
     *
     * Overrides are limited to the sites Navigation propagates the node to, because
     * an override for a site without the node fails the import. `$locales` maps site
     * IDs to `elements_sites` rows, and `$siteSettings` is the payload's menu site
     * settings, keyed by site handle. A node disabled globally (`$enabled`) is disabled
     * on every site, as in the source plugin. A new multi-site node is saved enabled
     * globally with its status held per site (Node::beforeSave()), so the global flag
     * has to be folded into each site's status here. Returns null when no site the menu is
     * enabled for has content for the node, as Navigation can't create it anywhere.
     */
    public static function localizedNodeContent(array $locales, array $siteSettings, string $propagationMethod, bool $enabled = true): ?array
    {
        if ($locales === []) {
            return null;
        }

        $sitesService = Craft::$app->getSites();
        $primarySiteId = (int)$sitesService->getPrimarySite()->id;
        $enabledSites = [];

        foreach ($sitesService->getAllSites() as $site) {
            if (!empty($siteSettings[$site->handle]['enabled'])) {
                $enabledSites[(int)$site->id] = $site;
            }
        }

        // Prefer the primary site, then the first site the menu is enabled for.
        $sourceSiteId = null;

        foreach (array_merge([$primarySiteId], array_keys($enabledSites)) as $siteId) {
            if (isset($locales[$siteId], $enabledSites[$siteId])) {
                $sourceSiteId = $siteId;

                break;
            }
        }

        if ($sourceSiteId === null) {
            return null;
        }

        $sourceSite = $enabledSites[$sourceSiteId];

        $siteOverrides = [];

        foreach ($locales as $siteId => $locale) {
            $site = $enabledSites[$siteId] ?? null;

            if (!$site || $site->id === $sourceSite->id) {
                continue;
            }

            // The same rule as Node::getSupportedSites(), applied to the node's source site.
            $propagates = match ($propagationMethod) {
                MenuSettings::PROPAGATION_METHOD_NONE => false,
                MenuSettings::PROPAGATION_METHOD_SITE_GROUP => $site->groupId === $sourceSite->groupId,
                MenuSettings::PROPAGATION_METHOD_LANGUAGE => $site->language === $sourceSite->language,
                default => true,
            };

            if ($propagates) {
                $siteOverrides[$site->handle] = [
                    'title' => (string)($locale['title'] ?? ''),
                    'enabledForSite' => $enabled && $locale['enabled'],
                ];
            }
        }

        $source = $locales[$sourceSiteId];

        return [
            'siteId' => $sourceSiteId,
            'siteHandle' => $sourceSite->handle,
            'title' => (string)($source['title'] ?? ''),
            'enabledForSite' => $enabled && $source['enabled'],
            'siteOverrides' => $siteOverrides,
        ];
    }

    /**
     * Removes the skipped rows from a flat list whose `parentId` values are already set.
     * A skipped row's children move up to its own parent (or the root), so they keep
     * their place in the tree. buildNestedTree() keeps a node whose parent is missing
     * too, as a root node.
     */
    public static function removeSkippedRows(array $flat, array $skippedIds): array
    {
        if ($skippedIds === []) {
            return $flat;
        }

        $parentIds = [];

        foreach ($flat as $row) {
            $parentIds[(int)$row['id']] = $row['parentId'] ?? null;
        }

        $kept = [];

        foreach ($flat as $row) {
            if (isset($skippedIds[(int)$row['id']])) {
                continue;
            }

            $parentId = $row['parentId'] ?? null;

            while ($parentId !== null && isset($skippedIds[(int)$parentId])) {
                $parentId = $parentIds[(int)$parentId] ?? null;
            }

            $row['parentId'] = $parentId;
            $kept[] = $row;
        }

        return $kept;
    }

    /**
     * Whether each element is live (enabled, and enabled for the site) on each site it
     * has content for, indexed by element ID and site ID.
     */
    public static function loadElementLiveStatus(array $elementIds): array
    {
        $elementIds = array_values(array_unique(array_filter(array_map('intval', $elementIds))));

        if ($elementIds === []) {
            return [];
        }

        $rows = (new Query())
            ->select(['es.elementId', 'es.siteId', 'e.enabled', 'enabledForSite' => 'es.enabled'])
            ->from(['es' => '{{%elements_sites}}'])
            ->innerJoin(['e' => '{{%elements}}'], '[[e.id]] = [[es.elementId]]')
            ->where(['es.elementId' => $elementIds])
            ->all();

        $status = [];

        foreach ($rows as $row) {
            $status[(int)$row['elementId']][(int)$row['siteId']] = (bool)$row['enabled'] && (bool)$row['enabledForSite'];
        }

        return $status;
    }

    /**
     * Navigation disables a new element node on each site where the element version it
     * links to isn't live (Node::_applyLinkedElementStatuses()). Site overrides are saved
     * after the node exists, so they miss that check. Applies the same rule to them:
     * the version on the override's linked site, else the site itself, else the one the
     * node links to on its source site. `$liveBySite` comes from loadElementLiveStatus().
     */
    public static function applyLinkedElementSiteStatus(array $node, array $liveBySite): array
    {
        if (empty($node['linkedElementUid']) || empty($node['siteOverrides'])) {
            return $node;
        }

        $sitesService = Craft::$app->getSites();
        $ownerSiteHandle = $node['linkedElementSiteHandle'] ?? $node['sourceSiteHandle'] ?? null;
        $ownerSiteId = $ownerSiteHandle ? $sitesService->getSiteByHandle($ownerSiteHandle)?->id : null;

        foreach ($node['siteOverrides'] as $siteHandle => $override) {
            $linkedSiteHandle = $override['linkedElementSiteHandle'] ?? $siteHandle;
            $linkedSiteId = $sitesService->getSiteByHandle((string)$linkedSiteHandle)?->id;
            $live = $liveBySite[(int)$linkedSiteId] ?? $liveBySite[(int)$ownerSiteId] ?? true;

            $node['siteOverrides'][$siteHandle]['enabledForSite'] = !empty($override['enabledForSite']) && $live;
        }

        return $node;
    }

    public static function singleSiteEnabled(int $siteId): array
    {
        $settings = [];

        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $settings[] = new MenuSiteSettings([
                'siteId' => (int)$site->id,
                'enabled' => (int)$site->id === $siteId,
            ]);
        }

        return $settings;
    }

    public static function parseCustomAttributes(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (!is_string($value) || trim($value) === '') {
            return [];
        }

        try {
            $decoded = Json::decode($value);
        } catch (\Throwable) {
            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * FreeNav stores custom attributes as `{key, value}` rows. Navigation reads
     * `{attribute, value}` rows and skips anything else, so map the name across.
     */
    public static function parseFreeNavCustomAttributes(mixed $value): array
    {
        $attributes = [];

        foreach (self::parseCustomAttributes($value) as $row) {
            if (!is_array($row)) {
                continue;
            }

            // Rows already in Navigation's shape keep their attribute name.
            $name = $row['attribute'] ?? $row['key'] ?? null;

            if (!is_string($name) || trim($name) === '') {
                continue;
            }

            $attributes[] = [
                'attribute' => $name,
                'value' => $row['value'] ?? '',
            ];
        }

        return $attributes;
    }

    public static function mergeImportResult(MigrationResult $result, MenuImportResult $import): void
    {
        foreach ($import->warnings as $warning) {
            $result->addLine(\verbb\navigation\migrations\plugins\Line::warning($warning, 1));
        }

        foreach ($import->errors as $error) {
            $result->addLine(\verbb\navigation\migrations\plugins\Line::error($error, 1));
            $result->ok = false;
            $result->incrementStat('errors');
        }

        $result->incrementStat('nodesCreated', $import->nodesCreated);
        $result->incrementStat('nodesSkipped', $import->nodesSkipped);
    }

    /**
     * Element-backed node types without a resolvable link are downgraded so import can succeed.
     */
    public static function normalizeImportedNode(array $node): array
    {
        $elementTypes = [Entry::class, Category::class, Asset::class, Product::class, Site::class];
        $type = $node['type'] ?? null;

        if (!in_array($type, $elementTypes, true) || !empty($node['linkedElementUid'])) {
            return [$node, null];
        }

        $title = (string)($node['title'] ?? 'Untitled');
        $warning = "Node “{$title}” has no linked element; converted to Custom URL.";

        $node['type'] = Custom::class;
        unset($node['linkedElementUid'], $node['linkedElementType']);

        if (empty($node['url'])) {
            $node['url'] = '#';
        }

        return [$node, $warning];
    }

    public static function finalizeNode(array $node, ?callable $onWarning = null): array
    {
        [$node, $warning] = self::normalizeImportedNode($node);

        if ($warning && $onWarning) {
            $onWarning($warning);
        }

        $urlWarning = self::unexpandedUrlWarning($node);

        if ($urlWarning && $onWarning) {
            $onWarning($urlWarning);
        }

        return $node;
    }

    /**
     * FreeNav, Navkit and Navigate expand environment variables and aliases in custom
     * URLs, and Olivemenus replaces `{@alias}` tokens. Navigation deliberately expands
     * neither, so the URL is copied as it is and the migration flags it for review.
     * Only Custom URL nodes use their URL. Menu keeps a URL on every node type.
     */
    public static function unexpandedUrlWarning(array $node): ?string
    {
        if (($node['type'] ?? null) !== Custom::class) {
            return null;
        }

        $url = $node['url'] ?? null;

        if (!is_string($url) || !preg_match('/^\s*[$@]|\{@/', $url)) {
            return null;
        }

        $title = (string)($node['title'] ?? '');

        return "Node “{$title}” has the URL “{$url}”, but Navigation doesn’t expand environment variables or aliases in URLs. Replace it with a relative path or a site token such as {site.baseUrl}.";
    }
}
