<?php
namespace verbb\navigation\helpers;

use verbb\navigation\Navigation;
use verbb\navigation\elements\Menu as MenuElement;
use verbb\navigation\elements\Node;
use verbb\navigation\models\MenuImportResult;
use verbb\navigation\models\MenuSettings;
use verbb\navigation\models\MenuSiteSettings;
use verbb\navigation\models\NodeSiteSettings;
use verbb\navigation\nodetypes\Dynamic;
use verbb\navigation\nodetypes\Site;

use Craft;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\elements\Entry;
use craft\fields\ContentBlock;
use craft\fields\Matrix;
use craft\helpers\ArrayHelper;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;

use DateTime;
use RuntimeException;
use Throwable;

class ImportExportHelper
{
    // Static Methods
    // =========================================================================

    public static function generateMenuExport(MenuSettings $menu, ?int $siteId = null): array
    {
        $allSites = $siteId === null;

        if ($siteId === null) {
            $primarySiteId = (int)Craft::$app->getSites()->getPrimarySite()->id;
            $menuSiteIds = $menu->getSiteIds();
            // A menu can exist only on a secondary site. Its default export
            // must read a supported locale rather than silently exporting no links.
            $siteId = in_array($primarySiteId, $menuSiteIds, true)
                ? $primarySiteId
                : ($menuSiteIds[0] ?? $primarySiteId);
        }

        $sourceSite = Craft::$app->getSites()->getSiteById($siteId);

        $payload = [
            'exportVersion' => self::EXPORT_VERSION,
            'exportedAt' => (new DateTime())->format(DateTime::ATOM),
            'sourceSiteHandle' => $sourceSite?->handle,
            'menu' => self::_exportMenuSettings($menu),
            'nodes' => self::_exportNodeTree($menu, $siteId, $allSites),
        ];

        $menuFieldValues = self::_exportMenuFieldValues($menu, $siteId);

        if ($menuFieldValues !== []) {
            $payload['menuFieldValues'] = $menuFieldValues;
        }

        return $payload;
    }

    /**
     * Accepts a decoded array or JSON string.
     */
    public static function importMenuFromJson(array|string $json, string $menuAction = 'create'): MenuImportResult
    {
        $result = new MenuImportResult();

        if (is_string($json)) {
            try {
                $json = Json::decode($json);
            } catch (Throwable $e) {
                $result->addImportError('Invalid JSON: ' . $e->getMessage());

                return $result;
            }
        }

        if (!is_array($json)) {
            $result->addImportError('The import must contain a menu object.');

            return $result;
        }

        if (isset($json[0]) && is_array($json[0])) {
            $json = $json[0];
        }

        if (!self::_validateExportPayload($json, $result)) {
            return $result;
        }

        $menuData = $json['menu'];
        $handle = (string)($menuData['handle'] ?? '');
        $existingMenu = $handle !== '' ? Navigation::$plugin->getMenus()->getMenuByHandle($handle) : null;

        if ($menuAction === 'update') {
            if (!$existingMenu) {
                $result->addImportError("No existing menu found with handle “{$handle}”.");

                return $result;
            }

        } elseif ($existingMenu) {
            $menuData['handle'] = self::_uniqueMenuHandle($handle);
        }

        try {
            $menu = self::_createMenuFromImport($menuData, $menuAction === 'update' ? clone $existingMenu : null);
        } catch (Throwable $e) {
            $result->addImportError('Invalid menu settings: ' . $e->getMessage());
            $result->menu = $existingMenu;

            return $result;
        }

        // No configuration or content writes before the complete type preflight.
        self::_preflightNodeTree($json['nodes'] ?? [], $result);

        if ($result->hasImportErrors()) {
            $result->menu = $existingMenu;

            return $result;
        }

        $config = Craft::$app->getProjectConfig();
        $configBefore = $config->get('navigation');
        $timestampBefore = $config->get('dateModified');
        $writeYaml = $config->writeYamlAutomatically;
        $config->writeYamlAutomatically = false;
        $transaction = Craft::$app->getDb()->beginTransaction();
        $committed = false;

        try {
            // An import is one logical edit. Listeners get a single consolidated invalidation once it commits,
            // and none when it rolls back, rather than several events for every imported node.
            Navigation::$plugin->getNavigationCache()->batchInvalidations(function() use ($menu, $menuAction, $json, $result, $transaction, &$committed) {
                if (!Navigation::$plugin->getMenus()->saveMenu($menu)) {
                    throw new RuntimeException('Invalid menu settings: ' . Json::encode($menu->getErrors()));
                }

                $savedMenu = Navigation::$plugin->getMenus()->getMenuByHandle($menu->handle);

                if (!$savedMenu) {
                    throw new RuntimeException('Menu could not be reloaded.');
                }

                $result->menu = $savedMenu;
                $siteId = self::_resolveSiteIdByHandle($json['sourceSiteHandle'] ?? null)
                    ?? (int)Craft::$app->getSites()->getPrimarySite()->id;

                if ($menuAction === 'update') {
                    self::_deleteMenuNodes($savedMenu);
                }

                $skippedBefore = $result->nodesSkipped;

                // Check menu limits once against the finished tree, rather than reloading the whole tree for every
                // inserted node. Nodes can come from any of the menu's sites, so each site gets a batch.
                self::_batchStructureLimits($savedMenu, $savedMenu->getSiteIds(), function() use ($json, $savedMenu, $siteId, $result) {
                    self::_importNodeTree($json['nodes'] ?? [], $savedMenu, null, $siteId, $result);
                });
                self::_importMenuFieldValues($savedMenu, $json['menuFieldValues'] ?? [], $result);

                if ($result->hasImportErrors() || $result->nodesSkipped > $skippedBefore) {
                    throw new RuntimeException('Menu import failed; original content was preserved.');
                }

                $transaction->commit();
                $committed = true;
            });
        } catch (Throwable $e) {
            if ($committed) {
                // Only the consolidated invalidation (or one of its listeners) failed. The import is saved, so
                // rolling back here would put stale project config over it and misreport the result.
                Craft::warning('Menu import was saved, but invalidating its cache failed: ' . $e->getMessage(), __METHOD__);

                return $result;
            }

            $transaction->rollBack();
            // Database rollback restores elements/structures, but Project Config also
            // retains a working copy in memory for its deferred YAML write. Restore it
            // without replaying lifecycle events against the already-restored database.
            $muteEvents = $config->muteEvents;
            $config->muteEvents = true;

            try {
                $config->set('navigation', $configBefore, null, false);
                $config->set('dateModified', $timestampBefore, null, false);
            } finally {
                $config->muteEvents = $muteEvents;
            }

            if ($existingMenu) {
                // Reassert the original active layouts through Craft's service. This also
                // clears cached replacement field-element UIDs left behind by rollback.
                foreach (array_filter([$existingMenu->fieldLayoutId, $existingMenu->menuFieldLayoutId]) as $layoutId) {
                    Craft::$app->getFields()->restoreLayoutById((int)$layoutId);
                }
            }

            Navigation::$plugin->getMenus()->resetCache();

            if (!$result->hasImportErrors()) {
                $result->addImportError($e->getMessage());
            }

            $result->menu = $existingMenu ? Navigation::$plugin->getMenus()->getMenuById($existingMenu->id) : null;
            $result->nodesCreated = 0;
        } finally {
            $config->writeYamlAutomatically = $writeYaml;
        }

        return $result;
    }

    public static function resolveImportFileLocation(string $filename, ?string $basePath = null): ?string
    {
        if (!preg_match(self::IMPORT_FILENAME_PATTERN, $filename)) {
            return null;
        }

        $basePath ??= Craft::$app->getPath()->getTempPath();
        $path = $basePath . DIRECTORY_SEPARATOR . $filename;

        return is_file($path) ? $path : null;
    }

    /** Only built-in selectors have a known portable identity; custom node data stays opaque. */
    private static function _nodeSourceOptions(Node $node): ?array
    {
        if (is_a($node->type, Site::class, true)) {
            return ['siteId', Craft::$app->getSites()->getAllSites()];
        }

        if (!is_a($node->type, Dynamic::class, true)) {
            return null;
        }

        return match ($node->data['dynamicSource'] ?? null) {
            'entrySection' => ['sectionId', Craft::$app->getEntries()->getAllSections()],
            'categoryGroup' => ['groupId', Craft::$app->getCategories()->getAllGroups()],
            'assetVolume' => ['volumeId', Craft::$app->getVolumes()->getAllVolumes()],
            'productType' => ['productTypeId', Craft::$app->getPlugins()->getPlugin('commerce')?->getProductTypes()->getAllProductTypes() ?? []],
            default => null,
        };
    }


    // Constants
    // =========================================================================

    public const EXPORT_VERSION = '1.0.0';

    public const IMPORT_FILENAME_PATTERN = '/^navigation-import-\d{6}_\d{6}(?:-[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12})?\.json$/D';


    // Private Methods
    // =========================================================================

    private static function _validateExportPayload(array $json, MenuImportResult $result): bool
    {
        $version = $json['exportVersion'] ?? $json['navigation'] ?? null;

        if (!$version) {
            $result->addImportError('Missing exportVersion.');

            return false;
        }

        if ($version !== self::EXPORT_VERSION) {
            $result->addWarning("Export version {$version} differs from supported " . self::EXPORT_VERSION . '. Import may be incomplete.');
        }

        if (empty($json['menu']) || !is_array($json['menu'])) {
            $result->addImportError('Missing menu block.');

            return false;
        }

        if (empty($json['menu']['handle'])) {
            $result->addImportError('Missing menu handle.');

            return false;
        }

        if (!isset($json['nodes']) || !is_array($json['nodes'])) {
            $result->addImportError('Missing nodes array.');

            return false;
        }

        return true;
    }

    private static function _exportMenuSettings(MenuSettings $menu): array
    {
        $data = [
            'name' => $menu->name,
            'handle' => $menu->handle,
            'instructions' => $menu->instructions,
            'propagationMethod' => $menu->propagationMethod,
            'titleTranslationMethod' => $menu->titleTranslationMethod,
            'titleTranslationKeyFormat' => $menu->titleTranslationKeyFormat,
            'defaultEnabledForPropagatedSites' => $menu->defaultEnabledForPropagatedSites,
            'maxNodes' => $menu->maxNodes,
            'maxLevels' => $menu->maxLevels,
            'maxNodesSettings' => $menu->maxNodesSettings,
            'defaultPlacement' => $menu->defaultPlacement,
            'showSiteMenu' => $menu->showSiteMenu,
            'permissions' => NodeTypeHelper::resolvePermissionsTypeKeys($menu->permissions),
            'nodeFieldLayout' => $menu->getFieldLayout()->getConfig(),
            'menuFieldLayout' => $menu->getMenuFieldLayout()->getConfig(),
            'siteSettings' => [],
        ];

        foreach ($menu->getSiteSettings() as $siteSettings) {
            $site = Craft::$app->getSites()->getSiteById($siteSettings->siteId);

            if (!$site) {
                continue;
            }

            $data['siteSettings'][$site->handle] = [
                'enabled' => (bool)$siteSettings->enabled,
            ];
        }

        return $data;
    }

    private static function _exportNodeTree(MenuSettings $menu, int $siteId, bool $allSites): array
    {
        // Default backups include independent branches from every site, while
        // shared nodes appear once. An explicit site still requests a scoped export.
        $nodes = Node::find()
            ->menuId($menu->id)
            ->siteId($allSites ? '*' : $siteId)
            ->unique()
            ->preferSites([$siteId])
            ->status(null)
            ->all();

        if (!$nodes) {
            return [];
        }

        $childrenMap = [];

        foreach ($nodes as $node) {
            $parent = $node->getParent();
            $parentKey = $parent ? (int)$parent->id : 0;
            $childrenMap[$parentKey][] = $node;
        }

        return self::_exportNodeBranch($childrenMap, 0, $siteId);
    }

    private static function _exportNodeBranch(array $childrenMap, int $parentId, int $siteId): array
    {
        $branch = [];

        foreach ($childrenMap[$parentId] ?? [] as $node) {
            $branch[] = self::_exportNode($node, $siteId, $childrenMap);
        }

        return $branch;
    }

    private static function _exportNode(Node $node, int $siteId, array $childrenMap): array
    {
        $data = [
            'title' => $node->title,
            'sourceSiteHandle' => Craft::$app->getSites()->getSiteById($node->siteId)?->handle,
            'type' => $node->type,
            'classes' => $node->classes,
            'urlSuffix' => $node->urlSuffix,
            'newWindow' => (bool)$node->newWindow,
            'customAttributes' => $node->customAttributes,
            'data' => self::_exportNodeData($node->data),
            'enabled' => (bool)$node->enabled,
            'enabledForSite' => (bool)$node->getEnabledForSite(),
            'children' => self::_exportNodeBranch($childrenMap, (int)$node->id, $siteId),
        ];

        if ($sourceOptions = self::_nodeSourceOptions($node)) {
            [$field, $sources] = $sourceOptions;

            if (isset($node->data[$field]) && $node->data[$field] !== '') {
                $source = ArrayHelper::firstWhere($sources, 'id', (int)$node->data[$field]);
                $data['sourceHandle'] = $source?->handle;
            }
        }

        $fieldValues = self::_exportFieldValues($node);

        if ($fieldValues !== []) {
            $data['fieldValues'] = $fieldValues;
        }

        if ($node->elementId) {
            // Export the shared identity even when the link's locale differs
            // from the site currently selected in the control panel.
            $element = Craft::$app->getElements()->getElementById($node->elementId, null, '*');

            if ($element instanceof ElementInterface) {
                $data['linkedElementUid'] = $element->uid;
                $data['linkedElementType'] = get_class($element);
            }
        }

        if (isset($data['linkedElementUid'])) {
            // While its element is disabled, a link the author disabled looks the same as one that follows the element.
            // Export which sites were the author's choice by handle, because the stored IDs only suit this database.
            foreach ($node->data[Node::LINKED_ELEMENT_STATUS_OVERRIDE_DATA_KEY] ?? [] as $nodeSiteId => $source) {
                [$elementId, $linkedSiteId] = array_pad(explode(':', (string)$source, 2), 2, null);

                if ((int)$elementId !== (int)$node->elementId || !$linkedSiteId) {
                    continue;
                }

                $nodeSite = Craft::$app->getSites()->getSiteById((int)$nodeSiteId);
                $linkedSite = Craft::$app->getSites()->getSiteById((int)$linkedSiteId);

                if ($nodeSite && $linkedSite) {
                    $data['manuallyDisabledSites'][$nodeSite->handle] = $linkedSite->handle;
                }
            }
        }

        if (($url = $node->getRawUrl()) !== null) {
            $data['url'] = $url;
        }

        $siteOverrides = self::_exportNodeSiteOverrides($node);

        if ($siteOverrides !== []) {
            $data['siteOverrides'] = $siteOverrides;
        }

        $linkedSite = Craft::$app->getSites()->getSiteById($node->getElementSiteId());

        if ($linkedSite) {
            $data['linkedElementSiteHandle'] = $linkedSite->handle;
        }

        return $data;
    }

    /**
     * Strip internal builder flags from exported node data.
     */
    private static function _exportNodeData(array $data): array
    {
        $keys = [
            Node::PENDING_PUBLISH_DATA_KEY,
            Node::PENDING_DELETE_DATA_KEY,
            Node::PENDING_DELETE_STATE_DATA_KEY,
            Node::PENDING_EDIT_DATA_KEY,
            Node::LINKED_ELEMENT_DISABLED_DATA_KEY,
            Node::LINKED_ELEMENT_DISABLED_STATE_DATA_KEY,
            Node::LINKED_ELEMENT_STATUS_OVERRIDE_DATA_KEY,
        ];

        foreach ($keys as $key) {
            unset($data[$key]);
        }

        return $data;
    }

    private static function _exportNodeSiteOverrides(Node $node): array
    {
        if (!$node->id) {
            return [];
        }

        $overrides = [];

        foreach (Navigation::$plugin->getNodeSites()->getAllSettingsForNode($node->id) as $settings) {
            $site = Craft::$app->getSites()->getSiteById($settings->siteId);

            if (!$site || $site->id === $node->siteId) {
                continue;
            }

            $block = array_filter([
                'url' => $settings->url,
                'urlSuffix' => $settings->urlSuffix,
                'linkedElementSiteHandle' => ($settings->linkedElementSiteId
                    ? Craft::$app->getSites()->getSiteById($settings->linkedElementSiteId)?->handle
                    : null),
            ], static fn($value) => $value !== null && $value !== '');

            if ($block !== []) {
                $overrides[$site->handle] = $block;
            }
        }

        // Shared identities still have independently authored Craft content.
        foreach (Node::find()->id($node->id)->site('*')->status(null)->all() as $localized) {
            $site = Craft::$app->getSites()->getSiteById($localized->siteId);

            if (!$site || $site->id === $node->siteId) {
                continue;
            }

            $overrides[$site->handle] = array_merge($overrides[$site->handle] ?? [], [
                'title' => $localized->title,
                'enabledForSite' => (bool)$localized->getEnabledForSite(),
                'fieldValues' => self::_exportFieldValues($localized),
            ]);
        }

        return $overrides;
    }

    private static function _exportFieldValues(ElementInterface $element): array
    {
        self::_includeHiddenMatrixEntries($element);

        return $element->getSerializedFieldValues();
    }

    /**
     * Matrix fields only serialize the entries visitors can see, which would drop the rest from a backup.
     */
    private static function _includeHiddenMatrixEntries(ElementInterface $element): void
    {
        foreach ($element->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            if ($field instanceof ContentBlock) {
                self::_includeHiddenMatrixEntries($element->getFieldValue($field->handle));

                continue;
            }

            if (!$field instanceof Matrix) {
                continue;
            }

            $query = $field->normalizeValue(null, $element)->status(null);
            $entries = $query->all();

            foreach ($entries as $entry) {
                // Serialized entries have no dates or site statuses, so an entry that's scheduled, expired or disabled
                // for this site would be restored as visible. Export it as disabled instead.
                $entry->enabled = $entry->getStatus() === Entry::STATUS_LIVE;
                self::_includeHiddenMatrixEntries($entry);
            }

            $query->setCachedResult($entries);
            $element->setFieldValue($field->handle, $query);
        }
    }

    private static function _exportMenuFieldValues(MenuSettings $menu, int $sourceSiteId): array
    {
        $values = [];

        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $menuElement = MenuElement::find()
                ->id($menu->id)
                ->siteId($site->id)
                ->status(null)
                ->one();

            if (!$menuElement) {
                continue;
            }

            $fieldValues = self::_exportFieldValues($menuElement);

            if ($fieldValues === []) {
                continue;
            }

            $values[$site->handle] = $fieldValues;
        }

        if ($values === [] && $sourceSiteId) {
            return [];
        }

        return $values;
    }

    private static function _createMenuFromImport(array $data, ?MenuSettings $existingMenu = null): MenuSettings
    {
        $menu = $existingMenu ?? new MenuSettings();
        $siteSettingsData = ArrayHelper::remove($data, 'siteSettings');
        $hasNodeLayout = array_key_exists('nodeFieldLayout', $data);
        $hasMenuLayout = array_key_exists('menuFieldLayout', $data);
        $nodeLayoutConfig = ArrayHelper::remove($data, 'nodeFieldLayout');
        $menuLayoutConfig = ArrayHelper::remove($data, 'menuFieldLayout');

        $menu->setAttributes($data, false);

        // Reuse the destination's global fields, but never share layout/tab
        // identities with the source menu. Older exports keep existing layouts.
        if ($hasNodeLayout) {
            $menu->setFieldLayout(self::_createImportedFieldLayout($nodeLayoutConfig ?? [], Node::class));
        }

        if ($hasMenuLayout) {
            $menu->setMenuFieldLayout(self::_createImportedFieldLayout($menuLayoutConfig ?? [], MenuElement::class));
        }

        if (is_array($siteSettingsData)) {
            $siteSettings = [];

            foreach ($siteSettingsData as $siteHandle => $settings) {
                $siteId = self::_resolveSiteIdByHandle((string)$siteHandle);

                if (!$siteId) {
                    continue;
                }

                $siteSettings[] = new MenuSiteSettings([
                    'siteId' => $siteId,
                    'enabled' => (bool)($settings['enabled'] ?? true),
                ]);
            }

            if ($siteSettings !== []) {
                $menu->setSiteSettings($siteSettings);
            }
        }

        if (!$existingMenu) {
            $menu->uid = StringHelper::UUID();
        }

        return $menu;
    }

    private static function _createImportedFieldLayout(array $config, string $type): FieldLayout
    {
        // Craft can omit unresolved custom fields while loading a layout.
        // Reject that before an update replaces content and silently loses values.
        foreach ($config['tabs'] ?? [] as $tab) {
            foreach ($tab['elements'] ?? [] as $element) {
                if (isset($element['fieldUid']) && !Craft::$app->getFields()->getFieldByUid($element['fieldUid'])) {
                    throw new RuntimeException('Missing global field with UID “' . $element['fieldUid'] . '”.');
                }
            }
        }

        $layout = FieldLayout::createFromConfig($config);
        $layout->type = $type;
        $layout->resetUids();

        return $layout;
    }

    /** Runs `$callback` inside a `StructureLimits` batch for each of the given sites, nested. */
    private static function _batchStructureLimits(MenuSettings $menu, array $siteIds, callable $callback): void
    {
        $siteId = array_shift($siteIds);

        if ($siteId === null) {
            $callback();

            return;
        }

        StructureLimits::batch($menu, (int)$siteId, fn() => self::_batchStructureLimits($menu, $siteIds, $callback));
    }

    private static function _importNodeTree(
        array $nodes,
        MenuSettings $menu,
        ?Node $parent,
        int $siteId,
        MenuImportResult $result,
    ): void {
        // Prepending each new sibling would otherwise reverse the exported
        // order. Keep the menu's authoring preference, but invert insertion order.
        if ($menu->defaultPlacement === MenuSettings::DEFAULT_PLACEMENT_BEGINNING) {
            $nodes = array_reverse($nodes);
        }

        foreach ($nodes as $nodeData) {
            $children = ArrayHelper::remove($nodeData, 'children', []);
            $siteOverrides = ArrayHelper::remove($nodeData, 'siteOverrides', []);
            // Older exports inherit the menu's source site. New whole-menu
            // exports retain the originating site of independent branches.
            $nodeSiteId = self::_resolveSiteIdByHandle($nodeData['sourceSiteHandle'] ?? null) ?? $siteId;

            $node = self::_createNodeFromImport($nodeData, $menu, $nodeSiteId, $result);

            if (!$node) {
                $result->nodesSkipped++;

                continue;
            }

            if ($parent) {
                $node->setParentId($parent->id);
            }

            if (!Craft::$app->getElements()->saveElement($node)) {
                $result->nodesSkipped++;
                $result->addImportError("Failed saving node “{$node->title}”: " . json_encode($node->getErrors()));

                continue;
            }

            // Saving a new node in a multi-site menu turns its global status into site statuses, which would leave
            // a disabled node enabled on the other sites. Restore it before applying each site's own status.
            if (!($nodeData['enabled'] ?? true) && $node->enabled) {
                $node->enabled = false;
                $node->setEnabledForSite((bool)($nodeData['enabledForSite'] ?? true));

                if (!Craft::$app->getElements()->saveElement($node, true, false)) {
                    $result->addImportError("Failed restoring disabled state for node “{$node->title}”.");

                    continue;
                }
            }

            $result->nodesCreated++;
            self::_importNodeSiteOverrides($node, $siteOverrides, $result);

            if ($children !== []) {
                self::_importNodeTree($children, $menu, $node, $nodeSiteId, $result);
            }
        }
    }

    private static function _createNodeFromImport(
        array $data,
        MenuSettings $menu,
        int $siteId,
        MenuImportResult $result,
    ): ?Node {
        $type = NodeTypeHelper::resolveTypeClass($data['type'] ?? null);

        if (!$type || !class_exists($type) || !self::_isRegisteredNodeType($type)) {
            $result->addImportError('Skipped node with unknown type: ' . ($data['type'] ?? '(empty)'));

            return null;
        }

        $node = new Node([
            'menuId' => $menu->id,
            'siteId' => $siteId,
            'type' => $type,
            'title' => $data['title'] ?? '',
            'classes' => $data['classes'] ?? null,
            'urlSuffix' => $data['urlSuffix'] ?? null,
            'newWindow' => (bool)($data['newWindow'] ?? false),
            'customAttributes' => $data['customAttributes'] ?? [],
            'data' => $data['data'] ?? [],
            'enabled' => (bool)($data['enabled'] ?? true),
        ]);

        // New exports resolve by handle before validation; older same-database backups retain their IDs.
        if (array_key_exists('sourceHandle', $data)) {
            $handle = $data['sourceHandle'];
            $sourceOptions = self::_nodeSourceOptions($node);

            if (!is_string($handle) || !$sourceOptions) {
                throw new RuntimeException("Invalid source reference for node “{$node->title}”.");
            }

            [$field, $sources] = $sourceOptions;
            $source = ArrayHelper::firstWhere($sources, 'handle', $handle);

            if (!$source) {
                throw new RuntimeException("Source “{$handle}” for node “{$node->title}” was not found.");
            }

            $node->data[$field] = (int)$source->id;
        }

        $node->setEnabledForSite((bool)($data['enabledForSite'] ?? true));

        if (array_key_exists('url', $data)) {
            $node->setUrl($data['url']);
        }

        if (!empty($data['fieldValues']) && is_array($data['fieldValues'])) {
            $node->setFieldValues($data['fieldValues']);
        }

        $linkedElementUid = $data['linkedElementUid'] ?? null;
        $linkedElementType = $data['linkedElementType'] ?? null;

        if ($linkedElementUid && $linkedElementType) {
            // Resolve identity across sites. The node's source site and explicit
            // linked-site handle below still determine which localized URL it uses.
            $element = Craft::$app->getElements()->getElementByUid($linkedElementUid, $linkedElementType, '*');

            if ($element instanceof ElementInterface) {
                $node->elementId = (int)$element->id;

                // Rebuild the author's choices with this database's element and site IDs.
                foreach ((array)($data['manuallyDisabledSites'] ?? []) as $nodeSiteHandle => $linkedSiteHandle) {
                    $nodeSiteId = self::_resolveSiteIdByHandle((string)$nodeSiteHandle);
                    $linkedSiteId = is_string($linkedSiteHandle) ? self::_resolveSiteIdByHandle($linkedSiteHandle) : null;

                    if ($nodeSiteId && $linkedSiteId) {
                        $node->data[Node::LINKED_ELEMENT_STATUS_OVERRIDE_DATA_KEY][$nodeSiteId] = $element->id . ':' . $linkedSiteId;
                    }
                }
            } else {
                $result->addWarning("Unresolved linked element UID “{$linkedElementUid}” for node “{$node->title}”.");
            }
        }

        if (!empty($data['linkedElementSiteHandle'])) {
            $linkedSiteId = self::_resolveSiteIdByHandle($data['linkedElementSiteHandle']);

            if ($linkedSiteId) {
                $node->setElementSiteId($linkedSiteId);
            }
        }

        return $node;
    }

    private static function _importNodeSiteOverrides(Node $node, array $siteOverrides, MenuImportResult $result): void
    {
        if (!$node->id || $siteOverrides === []) {
            return;
        }

        foreach ($siteOverrides as $siteHandle => $override) {
            if (!is_array($override)) {
                continue;
            }

            $siteId = self::_resolveSiteIdByHandle((string)$siteHandle);

            if (!$siteId) {
                $result->addWarning("Skipped node site override for unknown site “{$siteHandle}”.");

                continue;
            }

            if (array_key_exists('title', $override) || array_key_exists('enabledForSite', $override) || array_key_exists('fieldValues', $override)) {
                $localized = Node::find()->id($node->id)->siteId($siteId)->status(null)->one();

                if (!$localized) {
                    $result->addImportError("Missing node locale for site “{$siteHandle}”.");

                    continue;
                }

                if (array_key_exists('title', $override)) {
                    $localized->title = $override['title'];
                }

                if (array_key_exists('enabledForSite', $override)) {
                    $localized->setEnabledForSite((bool)$override['enabledForSite']);
                }

                if (isset($override['fieldValues']) && is_array($override['fieldValues'])) {
                    $localized->setFieldValues($override['fieldValues']);
                }

                if (!Craft::$app->getElements()->saveElement($localized, true, false)) {
                    $result->addImportError("Failed saving node content for site “{$siteHandle}”.");

                    continue;
                }
            }

            $settings = new NodeSiteSettings([
                'nodeId' => (int)$node->id,
                'siteId' => $siteId,
                'url' => $override['url'] ?? null,
                'urlSuffix' => $override['urlSuffix'] ?? null,
                'linkedElementSiteId' => !empty($override['linkedElementSiteHandle'])
                    ? self::_resolveSiteIdByHandle($override['linkedElementSiteHandle'])
                    : null,
            ]);

            if (!Navigation::$plugin->getNodeSites()->saveSettings($settings)) {
                $result->addImportError("Failed saving node site overrides for site “{$siteHandle}”.");
            }
        }
    }

    private static function _importMenuFieldValues(MenuSettings $menu, array $menuFieldValues, MenuImportResult $result): void
    {
        if ($menuFieldValues === [] || !$menu->id) {
            return;
        }

        foreach ($menuFieldValues as $siteHandle => $fieldValues) {
            if (!is_array($fieldValues) || $fieldValues === []) {
                continue;
            }

            $siteId = self::_resolveSiteIdByHandle((string)$siteHandle);

            if (!$siteId) {
                $result->addWarning("Skipped menu field values for unknown site “{$siteHandle}”.");

                continue;
            }

            if (!Navigation::$plugin->getMenus()->saveMenuContentFromDraft((int)$menu->id, $siteId, $fieldValues)) {
                $result->addImportError("Failed saving menu field values for site “{$siteHandle}”.");
            }
        }
    }

    private static function _deleteMenuNodes(MenuSettings $menu): void
    {
        $nodes = Node::find()
            ->menuId($menu->id)
            ->site('*')
            ->unique()
            ->status(null)
            ->all();

        // Delete deepest first, so Craft never has to move a node's children up before deleting it.
        usort($nodes, fn(Node $a, Node $b) => (int)$b->lft <=> (int)$a->lft);

        foreach ($nodes as $node) {
            if (!Craft::$app->getElements()->deleteElement($node, true)) {
                throw new RuntimeException('Could not replace menu: an existing node could not be deleted.');
            }
        }
    }

    private static function _uniqueMenuHandle(string $handle): string
    {
        $existingHandles = (new Query())
            ->select(['handle'])
            ->from(['{{%navigation_menus}}'])
            ->column();

        $unique = $handle;
        $suffix = 1;

        while (in_array($unique, $existingHandles, true)) {
            $unique = $handle . $suffix;
            $suffix++;
        }

        return $unique;
    }

    private static function _resolveSiteIdByHandle(?string $handle): ?int
    {
        $handle = trim((string)$handle);

        if ($handle === '') {
            return null;
        }

        $site = Craft::$app->getSites()->getSiteByHandle($handle);

        return $site ? (int)$site->id : null;
    }

    /**
     * Walk the payload and fail fast on unknown/unregistered node types before
     * any destructive replacement delete runs.
     */
    private static function _preflightNodeTree(array $nodes, MenuImportResult $result): void
    {
        foreach ($nodes as $nodeData) {
            if (!is_array($nodeData)) {
                $result->addImportError('Invalid node payload entry.');

                continue;
            }

            $type = NodeTypeHelper::resolveTypeClass($nodeData['type'] ?? null);

            if (!$type || !class_exists($type) || !self::_isRegisteredNodeType($type)) {
                $result->addImportError('Unknown or unregistered node type: ' . ($nodeData['type'] ?? '(empty)'));
            }

            $children = $nodeData['children'] ?? [];

            if (is_array($children) && $children !== []) {
                self::_preflightNodeTree($children, $result);
            }
        }
    }

    private static function _isRegisteredNodeType(string $typeClass): bool
    {
        foreach (Navigation::$plugin->getNodeTypes()->getRegisteredNodeTypes() as $nodeType) {
            if ($nodeType::class === $typeClass) {
                return true;
            }
        }

        return false;
    }
}
