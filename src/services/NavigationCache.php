<?php
namespace verbb\navigation\services;

use verbb\navigation\Navigation;
use verbb\navigation\deprecations\NavigationCacheDeprecations;
use verbb\navigation\elements\db\NodeQuery;
use verbb\navigation\elements\Node as NodeElement;
use verbb\navigation\events\NavigationCacheInvalidationEvent;
use verbb\navigation\models\MenuSettings;
use verbb\navigation\models\ProjectedNode;
use verbb\navigation\models\Settings;
use verbb\navigation\nodetypes\Dynamic;

use Craft;
use craft\base\Component;
use craft\base\ElementInterface;
use craft\elements\Entry;
use craft\fields\BaseRelationField;
use craft\fields\Matrix;
use craft\helpers\DateTimeHelper;
use craft\helpers\Json;
use craft\helpers\UrlHelper;

use yii\caching\TagDependency;

use DateTime;
use Throwable;

class NavigationCache extends Component
{
    // Constants
    // =========================================================================

    public const MODE_OFF = 'off';
    public const MODE_AUTO = 'auto';
    public const MODE_STATIC = 'static';
    public const MODE_MANUAL = 'manual';

    public const PROFILE_LITE = 'lite';
    public const PROFILE_STANDARD = 'standard';

    public const EVENT_INVALIDATE = 'invalidateNavigationCache';
    public const PROFILE_FULL = 'full';

    /** @deprecated in 4.0.0. Legacy cache tag prefix from before the menu rename. */
    private const LEGACY_MENU_TAG_PREFIX = 'navigation:nav:';


    // Traits
    // =========================================================================

    use NavigationCacheDeprecations;


    // Properties
    // =========================================================================

    private int $_invalidationBatchDepth = 0;
    private array $_pendingInvalidationTags = [];
    private array $_pendingInvalidationContexts = [];


    // Public Methods
    // =========================================================================

    /** Defer cache invalidation and emit one consolidated event after successful work. */
    public function batchInvalidations(callable $callback): mixed
    {
        $previousTags = $this->_pendingInvalidationTags;
        $previousContexts = $this->_pendingInvalidationContexts;
        $this->_invalidationBatchDepth++;

        try {
            $result = $callback();
        } catch (Throwable $e) {
            $this->_invalidationBatchDepth--;
            $this->_pendingInvalidationTags = $previousTags;
            $this->_pendingInvalidationContexts = $previousContexts;

            throw $e;
        }

        $this->_invalidationBatchDepth--;

        if ($this->_invalidationBatchDepth === 0) {
            $this->_flushInvalidationBatch();
        }

        return $result;
    }

    public function isEnabled(): bool
    {
        $mode = $this->_getMode();

        return $mode !== self::MODE_OFF;
    }

    public function shouldCacheQuery(NodeQuery $query): bool
    {
        if (!$this->isEnabled()) {
            return false;
        }

        if (
            $query->bypassReadCache
            || $query->internalReadFetch
            || $query->withMenu
            || $query->includePendingProjections
        ) {
            // Pending projections are preview-only — never share a public cache entry.
            return false;
        }

        if (Craft::$app->getRequest()->getIsCpRequest()
            || (!Craft::$app->getRequest()->getIsConsoleRequest() && Craft::$app->getRequest()->getIsPreview())) {
            return false;
        }

        if (Craft::$app->getRequest()->getIsConsoleRequest()) {
            return false;
        }

        if (!$query->menuId && !$query->handle) {
            return false;
        }

        if ($this->_getMode() === self::MODE_MANUAL && !$query->useNavigationCache) {
            return false;
        }

        // Only cache canonical nav-scoped tree shapes — arbitrary ElementQuery
        // filters (title/search/relatedTo/orderBy/…) share incomplete keys otherwise.
        if (!$this->_isCanonicalCacheableQuery($query)) {
            return false;
        }

        return true;
    }

    /**
     * Whether Dynamic nodes read by this query may use cached projections. Unlike the menu cache, this
     * doesn't depend on the query's filters, because projections depend only on each Dynamic node.
     */
    public function shouldCacheProjections(NodeQuery $query): bool
    {
        /* @var Settings $settings */
        $settings = Navigation::$plugin->getSettings();

        if (!$this->isEnabled() || !$settings->cacheProjectedChildren || $query->includePendingProjections) {
            return false;
        }

        $request = Craft::$app->getRequest();

        if ($request->getIsConsoleRequest() || $request->getIsCpRequest() || $request->getIsPreview()) {
            return false;
        }

        // A tokenized request can preview a draft without the preview param. Craft adds the previewed
        // element to matching queries, so its projection must never reach the shared cache.
        if ($request->getHadToken() || Craft::$app->getElements()->getPlaceholderElements() !== []) {
            return false;
        }

        return $this->_getMode() !== self::MODE_MANUAL || $query->useNavigationCache;
    }

    /**
     * Returns a Dynamic node's projected children from the cache, or projects and caches them.
     *
     * The cache entry depends on the element queries the projection ran, through Craft's own element cache
     * tags, so saving, deleting or moving content in the source clears it. It expires when a projected
     * element expires or when the source's next pending element goes live, because neither fires a save.
     *
     * @param callable(): ProjectedNode[] $project
     * @param callable(): ?DateTime $nextChangeDate
     * @return ProjectedNode[]
     */
    public function rememberProjectedChildren(NodeElement $parent, int $siteId, callable $project, callable $nextChangeDate): array
    {
        $cache = Craft::$app->getCache();
        $elements = Craft::$app->getElements();
        $key = $this->buildProjectionCacheKey($parent, $siteId);
        $payload = $cache->get($key);

        if (is_array($payload) && isset($payload['children'])) {
            // Pass the projection's dependencies on to any outer cache, such as a `{% cache %}` tag.
            $elements->collectCacheTags($payload['elementTags'] ?? []);

            if (!empty($payload['expiresAt'])) {
                $elements->setCacheExpiryDate(DateTimeHelper::toDateTime($payload['expiresAt']));
            }

            return $this->_hydrateProjectedChildren($payload['children'], $parent);
        }

        $elements->startCollectingCacheInfo();

        try {
            $children = $project();

            // Registered while collecting, so any outer cache expires with this projection.
            if ($nextChange = $nextChangeDate()) {
                $elements->setCacheExpiryDate($nextChange);
            }

            if ($staticDuration = $this->_getDuration()) {
                $elements->setCacheExpiryDate(DateTimeHelper::toDateTime(DateTimeHelper::currentTimeStamp() + $staticDuration));
            }
        } finally {
            [$dependency, $duration] = $elements->stopCollectingCacheInfo();
        }

        $expiresAt = $duration ? DateTimeHelper::currentTimeStamp() + $duration : null;

        // Craft merges the tags into an outer collection, such as a `{% cache %}` tag, but drops this
        // shorter expiry when the outer collection has none yet. Pass it on as a cache hit does.
        if ($expiresAt) {
            $elements->setCacheExpiryDate(DateTimeHelper::toDateTime($expiresAt));
        }

        $elementTags = $dependency instanceof TagDependency ? $dependency->tags : [];
        $tags = array_merge($elementTags, ['navigation', $this->nodeTag((int)$parent->id)], $this->collectSectionTagsFromNodes([$parent]));
        $menuUid = $parent->menuId ? Navigation::$plugin->getMenus()->getMenuById((int)$parent->menuId)?->uid : null;

        if ($menuUid) {
            $tags = array_merge($tags, $this->_menuInvalidationTags($menuUid), [$this->menuSiteTag($menuUid, $siteId)]);
        }

        $cache->set($key, [
            'children' => $this->_exportProjectedChildren($children),
            'elementTags' => $elementTags,
            'expiresAt' => $expiresAt,
        ], $expiresAt ? max(1, $expiresAt - DateTimeHelper::currentTimeStamp()) : null, new TagDependency(['tags' => array_values(array_unique($tags))]));

        return $children;
    }

    public function buildProjectionCacheKey(NodeElement $parent, int $siteId): string
    {
        // The node's settings and level decide the query and the projected levels. Projected URLs are
        // absolute, and a site or volume URL based on `@web` follows the request's host, so key by both.
        return sprintf(
            'navigation:projection:v2:%s:%s:%s',
            $parent->id,
            $siteId,
            sha1(Json::encode([
                $parent->type,
                (int)$parent->level,
                $parent->data,
                UrlHelper::siteUrl('', null, null, $siteId),
                Craft::getAlias('@web', false),
            ])),
        );
    }

    public function getCachedNodes(NodeQuery $query): ?array
    {
        if (!$this->shouldCacheQuery($query)) {
            return null;
        }

        $payload = Craft::$app->getCache()->get($this->buildCacheKey($query));

        if (!is_array($payload) || !isset($payload['nodes'])) {
            return null;
        }

        return $this->hydrateNodes($payload);
    }

    public function setCachedNodes(NodeQuery $query, array $nodes): void
    {
        if (!$this->shouldCacheQuery($query)) {
            return;
        }

        $payload = $this->exportNodes($nodes, $this->_getProfile());
        $tags = array_merge(
            $this->buildTagsForQuery($query),
            $this->collectSectionTagsFromNodes($nodes),
        );

        Craft::$app->getCache()->set(
            $this->buildCacheKey($query),
            $payload,
            $this->_getDuration(),
            new TagDependency(['tags' => $tags]),
        );
    }

    public function buildCacheKey(NodeQuery $query): string
    {
        $menuUid = $this->_resolveMenuUid($query);
        $siteId = $this->_resolveSiteId($query);
        $profile = $this->_getProfile();

        return sprintf(
            'navigation:tree:v6:%s:%s:%s:%s',
            $menuUid ?? 'unknown',
            $siteId ?? 'all',
            $profile,
            $this->buildCriteriaHash($query),
        );
    }

    public function buildCriteriaHash(NodeQuery $query): string
    {
        $criteria = [
            'status' => $query->status ?? null,
            'type' => $query->type,
            'level' => $query->level,
            'id' => $query->id,
            'limit' => $query->limit,
            'offset' => $query->offset ?? 0,
            'enabled' => $query->enabled,
            'hasUrl' => $query->hasUrl,
            'withNodeHierarchy' => $query->withNodeHierarchy,
            'withProjectedChildren' => $query->withProjectedChildren,
        ];

        return sha1(Json::encode($criteria));
    }

    public function buildTagsForQuery(NodeQuery $query): array
    {
        // Root tag so invalidateByHandle(null) can flush every navigation tree entry.
        $tags = ['navigation'];
        $menuUid = $this->_resolveMenuUid($query);
        $siteId = $this->_resolveSiteId($query);

        if ($menuUid) {
            $tags[] = $this->menuTag($menuUid);

            if ($siteId) {
                $tags[] = $this->menuSiteTag($menuUid, $siteId);
            }
        }

        return $tags;
    }

    public function menuTag(string $menuUid): string
    {
        return 'navigation:menu:' . $menuUid;
    }

    public function menuSiteTag(string $menuUid, int $siteId): string
    {
        return 'navigation:menu:' . $menuUid . ':site:' . $siteId;
    }

    public function nodeTag(int $nodeId): string
    {
        return 'navigation:node:' . $nodeId;
    }

    public function sectionTag(string $sectionUid): string
    {
        return 'navigation:section:' . $sectionUid;
    }

    public function categoryGroupTag(string $groupUid): string
    {
        return 'navigation:categoryGroup:' . $groupUid;
    }

    public function volumeTag(string $volumeUid): string
    {
        return 'navigation:volume:' . $volumeUid;
    }

    public function productTypeTag(string $productTypeUid): string
    {
        return 'navigation:productType:' . $productTypeUid;
    }

    public function collectSectionTagsFromNodes(array $nodes): array
    {
        $tags = [];

        foreach ($nodes as $node) {
            if (!$node instanceof NodeElement) {
                continue;
            }

            if ($node->type !== Dynamic::class) {
                continue;
            }

            $tags = array_merge($tags, Navigation::$plugin->getDynamicSources()->getCacheTagsForNode($node));
        }

        return array_values(array_unique($tags));
    }

    public function invalidateSection(string $sectionUid): void
    {
        $this->invalidateTags([$this->sectionTag($sectionUid)]);
    }

    public function invalidateCategoryGroup(string $groupUid): void
    {
        $this->invalidateTags([$this->categoryGroupTag($groupUid)]);
    }

    public function invalidateVolume(string $volumeUid): void
    {
        $this->invalidateTags([$this->volumeTag($volumeUid)]);
    }

    public function invalidateProductType(string $productTypeUid): void
    {
        $this->invalidateTags([$this->productTypeTag($productTypeUid)]);
    }

    public function invalidateTags(array $tags): void
    {
        $this->_invalidate($tags);
    }

    public function invalidateMenu(string $menuUid): void
    {
        $tags = $this->_menuInvalidationTags($menuUid);
        $this->_invalidate($tags, menuUid: $menuUid);
    }

    public function invalidateMenuSite(string $menuUid, int $siteId): void
    {
        $tags = array_merge(
            $this->_menuInvalidationTags($menuUid),
            [$this->menuSiteTag($menuUid, $siteId)],
        );
        $this->_invalidate($tags, menuUid: $menuUid, siteId: $siteId);
    }

    public function invalidateNode(int $nodeId, ?string $menuUid = null, ?int $siteId = null): void
    {
        $tags = [$this->nodeTag($nodeId)];

        if ($menuUid) {
            $tags = array_merge($tags, $this->_menuInvalidationTags($menuUid));

            if ($siteId) {
                $tags[] = $this->menuSiteTag($menuUid, $siteId);
            }
        }

        $this->_invalidate($tags, menuUid: $menuUid, siteId: $siteId, nodeId: $nodeId);
    }

    public function invalidateByHandle(?string $handle = null): void
    {
        if ($handle === null) {
            $tags = ['navigation'];
            $this->_invalidate($tags);

            return;
        }

        $menu = Navigation::$plugin->getMenus()->getMenuByHandle($handle);

        if ($menu) {
            $this->invalidateMenu($menu->uid);
        }
    }

    public function exportNodes(array $nodes, string $profile): array
    {
        $exported = [];
        $fieldValues = [];

        if ($profile === self::PROFILE_STANDARD || $profile === self::PROFILE_FULL) {
            $fieldValues = $this->_serializeFieldValues($nodes);
        }

        if ($profile === self::PROFILE_FULL) {
            $this->_eagerLoadSnapshotRelations($nodes);
        }

        foreach ($nodes as $key => $node) {
            if (!$node instanceof NodeElement) {
                continue;
            }

            $exported[] = $this->exportNode($node, $profile, $fieldValues[$key] ?? null);
        }

        return ['nodes' => $exported, 'profile' => $profile];
    }

    public function exportNode(NodeElement $node, string $profile, ?array $fieldValues = null): array
    {
        $data = [
            'id' => $node->id,
            'title' => $node->title,
            'dateCreated' => $node->dateCreated?->format('c'),
            'dateUpdated' => $node->dateUpdated?->format('c'),
            'level' => $node->level,
            'menuId' => $node->menuId,
            'siteId' => $node->siteId,
            'type' => $node->type,
            'url' => $node->getRawUrl(),
            'classes' => $node->classes,
            'newWindow' => $node->newWindow,
            'customAttributes' => $node->customAttributes,
            'urlSuffix' => $node->urlSuffix,
            'data' => $node->data,
            'elementId' => $node->elementId,
            'elementSiteId' => $node->getElementSiteId(),
            'uid' => $node->uid,
            'fieldLayoutId' => $node->fieldLayoutId,
            'siteSettingsId' => $node->siteSettingsId,
            'canonicalId' => $node->canonicalId,
            'slug' => $node->slug,
            'uri' => $node->uri,
            'structureId' => $node->structureId,
            'root' => $node->root,
            'lft' => $node->lft,
            'rgt' => $node->rgt,
            'elementUrl' => $node->getRawElementUrl(),
            'enabled' => $node->enabled,
            'enabledForSite' => $node->getEnabledForSite(),
        ];

        if ($profile === self::PROFILE_STANDARD || $profile === self::PROFILE_FULL) {
            $data['fieldValues'] = $fieldValues ?? $node->getSerializedFieldValues();
        }

        if ($profile === self::PROFILE_FULL && $node->getElement()) {
            $data['elementSnapshot'] = $node->getElement()->toArray();
        }

        return $data;
    }

    public function hydrateNodes(array $payload): array
    {
        $nodes = [];

        foreach ($payload['nodes'] as $nodeData) {
            $node = new NodeElement();
            $node->id = $nodeData['id'];
            $node->title = $nodeData['title'];
            $node->dateCreated = DateTimeHelper::toDateTime($nodeData['dateCreated'] ?? null) ?: null;
            $node->dateUpdated = DateTimeHelper::toDateTime($nodeData['dateUpdated'] ?? null) ?: null;
            $node->level = $nodeData['level'];
            $node->menuId = $nodeData['menuId'];
            $node->siteId = $nodeData['siteId'];
            $node->type = $nodeData['type'];
            $node->newWindow = (bool)($nodeData['newWindow'] ?? false);
            $node->classes = $nodeData['classes'] ?? null;
            $node->urlSuffix = $nodeData['urlSuffix'] ?? null;
            $node->customAttributes = $nodeData['customAttributes'] ?? [];
            $node->data = $nodeData['data'] ?? [];
            $node->elementId = $nodeData['elementId'] ?? null;
            $node->setElementSiteId($nodeData['elementSiteId'] ?? $node->siteId);

            foreach (['uid', 'fieldLayoutId', 'siteSettingsId', 'canonicalId', 'slug', 'uri', 'structureId', 'root', 'lft', 'rgt'] as $attribute) {
                if (array_key_exists($attribute, $nodeData)) {
                    $node->$attribute = $nodeData[$attribute];
                }
            }

            $node->enabled = (bool)($nodeData['enabled'] ?? true);
            $node->setEnabledForSite((bool)($nodeData['enabledForSite'] ?? true));
            $node->setUrl($nodeData['url'] ?? null);
            $node->setElementUrl($nodeData['elementUrl'] ?? null);

            if (!empty($nodeData['fieldValues'])) {
                $node->setFieldValues($nodeData['fieldValues']);
            }

            if (!empty($nodeData['elementSnapshot'])) {
                // Full profile snapshots are re-applied lazily when templates access node.element.
            }

            $nodes[] = $node;
        }

        // Give each node the hydrated list as its query result, as populating them from a query does, so Craft's
        // lazy eager-loading (`eagerly()` on node fields) loads them together instead of per node.
        foreach ($nodes as $node) {
            $node->elementQueryResult = $nodes;
        }

        Navigation::$plugin->getNodeRead()->deferLinkedElements($nodes);
        Navigation::$plugin->getNodeRead()->deferMenus($nodes);

        return $nodes;
    }


    // Private Methods
    // =========================================================================

    /**
     * Serializes node field values with relation and Matrix fields loaded in one batch.
     *
     * Serializing a relation field's query value runs its own `ids()` query, so a menu with
     * an Assets or Entries field otherwise runs one query per node for each field. Eager-loading
     * with the criteria Craft's `BaseRelationField` uses for serialization (any status, drafts
     * and site) gives the same IDs in the same order.
     *
     * A Matrix field's value is a query for the node's nested entries, which serializing runs once
     * per node. Craft's own eager-loading criteria for Matrix match that query (live entries for the
     * node's site, owned by the node, in their sort order), so they're used as they are.
     *
     * This works on clones, because the original nodes are returned to templates, which expect
     * relation values to stay element queries filtered to live elements.
     */
    private function _serializeFieldValues(array $nodes): array
    {
        $groups = [];

        // Eager-loading resolves fields per source site, and a handle can be a relation field
        // in one layout but a different field type in another, so batch per site and layout.
        foreach ($nodes as $key => $node) {
            if (!$node instanceof NodeElement) {
                continue;
            }

            $handles = [];
            $matrixHandles = [];

            foreach ($node->getFieldLayout()?->getCustomFields() ?? [] as $field) {
                if ($field instanceof BaseRelationField) {
                    $handles[] = $field->handle;
                } elseif ($field::class === Matrix::class && !$node->hasEagerLoadedElements($field->handle)) {
                    // Only Craft's own Matrix field, since a subclass or another nested-element field may serialize
                    // its value differently. Entries a caller already eager-loaded are serialized as they are.
                    $matrixHandles[] = $field->handle;
                }
            }

            if (!$handles && !$matrixHandles) {
                continue;
            }

            $groupKey = $node->siteId . ':' . $node->fieldLayoutId . ':' . implode(',', $matrixHandles);
            $groups[$groupKey]['handles'] = $handles;
            $groups[$groupKey]['matrixHandles'] = $matrixHandles;
            $groups[$groupKey]['nodes'][$key] = clone $node;
        }

        $serialized = [];

        foreach ($groups as $group) {
            $with = array_map(fn(string $handle) => [$handle, [
                'status' => null,
                'drafts' => null,
                'siteId' => '*',
                'unique' => true,
            ]], $group['handles']);

            // No criteria, so the field's own eager-loading map applies.
            array_push($with, ...$group['matrixHandles']);

            Craft::$app->getElements()->eagerLoadElements(NodeElement::class, array_values($group['nodes']), $with);

            foreach ($group['nodes'] as $key => $clone) {
                $serialized[$key] = $clone->getSerializedFieldValues();
            }
        }

        return $serialized;
    }

    private function _exportProjectedChildren(array $children): array
    {
        $exported = [];

        foreach ($children as $child) {
            if (!$child instanceof ProjectedNode) {
                continue;
            }

            $element = $child->getElement();

            $exported[] = [
                'id' => $child->id,
                'uid' => $child->uid,
                'title' => $child->title,
                'uri' => $child->uri,
                'url' => $child->url,
                'level' => $child->level,
                'siteId' => $child->siteId,
                'elementId' => $child->elementId,
                'elementType' => $element ? $element::class : null,
                'children' => $this->_exportProjectedChildren($child->getChildren()),
            ];
        }

        return $exported;
    }

    private function _hydrateProjectedChildren(array $data, NodeElement $parent): array
    {
        $all = [];
        $children = $this->_buildProjectedChildren($data, $parent, $all);

        // Load the elements of the whole projection in one query per element type and site, on first access.
        $loaded = null;
        $loader = static function(ProjectedNode $node) use (&$all, &$loaded): ?ElementInterface {
            if ($loaded === null) {
                $loaded = [];
                $groups = [];

                foreach ($all as [$member, $type, $siteId]) {
                    if ($type && $member->elementId) {
                        $groups[$type . ':' . $siteId]['type'] = $type;
                        $groups[$type . ':' . $siteId]['siteId'] = $siteId;
                        $groups[$type . ':' . $siteId]['ids'][$member->elementId] = $member->elementId;
                    }
                }

                foreach ($groups as $group) {
                    if (!class_exists($group['type'])) {
                        continue;
                    }

                    $query = Craft::$app->getElements()->createElementQuery($group['type'])
                        ->id(array_values($group['ids']))
                        ->siteId($group['siteId'])
                        ->status(null);

                    foreach ($query->all() as $element) {
                        $loaded[$element->id . ':' . $group['siteId']] = $element;
                    }
                }
            }

            return $loaded[$node->elementId . ':' . $node->siteId] ?? null;
        };

        foreach ($all as [$node]) {
            $node->setElementLoader($loader);
        }

        return $children;
    }

    private function _buildProjectedChildren(array $data, NodeElement $parent, array &$all): array
    {
        $children = [];

        foreach ($data as $item) {
            $node = new ProjectedNode([
                'id' => (string)$item['id'],
                'uid' => (string)$item['uid'],
                'title' => (string)$item['title'],
                'uri' => $item['uri'] ?? null,
                'url' => $item['url'] ?? null,
                'level' => (int)$item['level'],
                'siteId' => (int)$item['siteId'],
                'elementId' => isset($item['elementId']) ? (int)$item['elementId'] : null,
                'parent' => $parent,
            ]);
            $node->children = $this->_buildProjectedChildren($item['children'] ?? [], $parent, $all);
            $all[] = [$node, $item['elementType'] ?? null, $node->siteId];
            $children[] = $node;
        }

        return $children;
    }

    private function _menuInvalidationTags(string $menuUid): array
    {
        return [
            $this->menuTag($menuUid),
            self::LEGACY_MENU_TAG_PREFIX . $menuUid,
        ];
    }

    private function _getMode(): string
    {
        /* @var Settings $settings */
        $settings = Navigation::$plugin->getSettings();

        return $settings->cacheMode ?? self::MODE_AUTO;
    }

    private function _getProfile(): string
    {
        /* @var Settings $settings */
        $settings = Navigation::$plugin->getSettings();

        return $settings->cacheProfile ?? self::PROFILE_STANDARD;
    }

    private function _getDuration(): ?int
    {
        if ($this->_getMode() === self::MODE_STATIC) {
            /* @var Settings $settings */
            $settings = Navigation::$plugin->getSettings();

            return $settings->cacheDuration ?? 86400;
        }

        return null;
    }

    private function _resolveMenuUid(NodeQuery $query): ?string
    {
        return $this->_resolveMenu($query)?->uid;
    }

    private function _resolveMenu(NodeQuery $query): ?MenuSettings
    {
        if ($query->handle) {
            return Navigation::$plugin->getMenus()->getMenuByHandle($query->handle);
        }

        if ($query->menuId) {
            $menuId = is_array($query->menuId) ? reset($query->menuId) : $query->menuId;

            return Navigation::$plugin->getMenus()->getMenuById((int)$menuId);
        }

        return null;
    }

    private function _resolveSiteId(NodeQuery $query): ?int
    {
        if ($query->siteId === null || $query->siteId === '*') {
            return Craft::$app->getSites()->getCurrentSite()->id;
        }

        if (is_array($query->siteId)) {
            return (int)reset($query->siteId);
        }

        return (int)$query->siteId;
    }

    private function _isCacheableScope(NodeQuery $query): bool
    {
        return (bool)($query->menuId || $query->handle);
    }

    /**
     * Returns the query's custom field criteria. `getCriteria()` returns them too, but uses reflection over every
     * custom field on the site, and leaves out fields whose handle matches a query getter, such as `criteria`.
     */
    private function _customFieldCriteria(NodeQuery $query): array
    {
        $criteria = get_object_vars($query->getBehavior('customFields'));

        // The behavior's own properties. The rest are custom field handles.
        unset($criteria['owner'], $criteria['hasMethods'], $criteria['canSetProperties']);

        return $criteria;
    }

    /**
     * Canonical front-end tree reads only — filters that change the result set but are
     * absent from buildCriteriaHash must bypass cache rather than collide (A05).
     */
    private function _isCanonicalCacheableQuery(NodeQuery $query): bool
    {
        // Cache one menu on one site. Wildcards, compound selectors and subclasses
        // have no representation in this cache's identity contract.
        if (($query->menuId !== null && $query->handle !== null)
            || $query::class !== NodeQuery::class
            || ($query->menuId !== null && !(is_scalar($query->menuId) && ctype_digit((string)$query->menuId)))
            || ($query->handle !== null && (!is_string($query->handle) || $query->handle === '' || str_contains($query->handle, '*')))
            || ($query->siteId !== null && !(is_scalar($query->siteId) && ctype_digit((string)$query->siteId)))
            || !($menu = $this->_resolveMenu($query))
            // Single-menu queries scope themselves to the menu's structure. Any other structure is a different read.
            || ($query->structureId !== null && (int)$query->structureId !== (int)$menu->structureId)) {
            return false;
        }

        $isCriterion = function($value) use (&$isCriterion): bool {
            if (is_array($value)) {
                foreach ($value as $item) {
                    if (!$isCriterion($item)) {
                        return false;
                    }
                }

                return true;
            }

            return $value === null || is_scalar($value);
        };

        foreach (['status', 'type', 'level', 'id', 'limit', 'offset', 'enabled', 'hasUrl'] as $attribute) {
            if (!$isCriterion($query->$attribute)) {
                return false;
            }
        }

        // Compare every SQL/query property and custom-field criterion with an untouched
        // query. Only the fields represented in buildCriteriaHash may vary. This also
        // fails closed when Craft or an extension introduces a new criterion.
        $defaults = NodeElement::find();
        $allowed = array_fill_keys([
            'menuId', 'handle', 'siteId', 'status', 'type', 'level', 'id', 'limit',
            'offset', 'enabled', 'hasUrl', 'withNodeHierarchy', 'withProjectedChildren',
            'useNavigationCache',
            // Linked elements are loaded fresh after a cache hit, so they don't change what is cached.
            'withLinkedElements',
        ], true);
        $criteria = get_object_vars($query) + $this->_customFieldCriteria($query);
        $defaultCriteria = get_object_vars($defaults) + $this->_customFieldCriteria($defaults);

        // Running a query (`one()`, `count()`, `exists()`) leaves Craft's prepared SQL and field lists
        // on it. They are derived from the criteria above, so they don't change what is read.
        unset($criteria['query'], $criteria['subQuery'], $criteria['customFields'], $criteria['generatedFields'], $criteria['structureId']);

        foreach ($criteria as $attribute => $value) {
            if (!isset($allowed[$attribute]) && $value !== ($defaultCriteria[$attribute] ?? null)) {
                // Craft initializes ordering with an Expression object on each query.
                // Compare its value, without loosening null/false/string distinctions.
                try {
                    if (serialize($value) !== serialize($defaultCriteria[$attribute] ?? null)) {
                        return false;
                    }
                } catch (Throwable) {
                    return false;
                }
            }
        }

        return true;
    }

    private function _invalidate(array $tags, ?string $menuUid = null, ?int $siteId = null, ?int $nodeId = null): void
    {
        $tags = array_values(array_unique($tags));

        if ($this->_invalidationBatchDepth > 0) {
            $this->_pendingInvalidationTags = array_values(array_unique(array_merge($this->_pendingInvalidationTags, $tags)));
            $this->_pendingInvalidationContexts[] = compact('menuUid', 'siteId', 'nodeId');

            return;
        }

        TagDependency::invalidate(Craft::$app->getCache(), $tags);
        $this->_triggerInvalidateEvent($tags, $menuUid, $siteId, $nodeId);
    }

    private function _flushInvalidationBatch(): void
    {
        if ($this->_pendingInvalidationTags === []) {
            $this->_pendingInvalidationContexts = [];

            return;
        }

        $tags = $this->_pendingInvalidationTags;
        $contexts = $this->_pendingInvalidationContexts;
        $this->_pendingInvalidationTags = [];
        $this->_pendingInvalidationContexts = [];
        $menuUid = $this->_sharedContextValue($contexts, 'menuUid');
        $siteId = $this->_sharedContextValue($contexts, 'siteId');
        $nodeId = $this->_sharedContextValue($contexts, 'nodeId');

        TagDependency::invalidate(Craft::$app->getCache(), $tags);
        $this->_triggerInvalidateEvent($tags, $menuUid, $siteId, $nodeId);
    }

    private function _sharedContextValue(array $contexts, string $key): mixed
    {
        $values = array_values(array_unique(array_column($contexts, $key), SORT_REGULAR));

        return count($values) === 1 ? $values[0] : null;
    }

    private function _triggerInvalidateEvent(array $tags, ?string $menuUid = null, ?int $siteId = null, ?int $nodeId = null): void
    {
        if (!$this->hasEventHandlers(self::EVENT_INVALIDATE)) {
            return;
        }

        $this->trigger(self::EVENT_INVALIDATE, new NavigationCacheInvalidationEvent([
            'tags' => $tags,
            'menuUid' => $menuUid,
            'siteId' => $siteId,
            'nodeId' => $nodeId,
        ]));
    }

    /**
     * Loads what the Full profile's element snapshots read, for every linked element at once.
     *
     * `toArray()` includes a structure element's `parentId` and an entry's `authorIds`, which run a query per element
     * when they aren't loaded. This matches the batch `NodeMcpTools` uses for its menu tree. The batched parent query
     * uses IDs, which gives narrower template cache tags than the per-element queries, so add the element type's tags too.
     */
    private function _eagerLoadSnapshotRelations(array $nodes): void
    {
        $elements = [];

        foreach ($nodes as $node) {
            if ($node instanceof NodeElement && ($element = $node->getElement())) {
                $elements[$element::class][(int)$element->siteId][spl_object_id($element)] = $element;
            }
        }

        $elementsService = Craft::$app->getElements();

        foreach ($elements as $class => $elementsBySite) {
            $authors = is_a($class, Entry::class, true) ? ['authors'] : [];
            $structured = false;

            foreach ($elementsBySite as $siteElements) {
                $structureElements = [];
                $otherElements = [];

                foreach ($siteElements as $element) {
                    if ($element->structureId) {
                        $structureElements[] = $element;
                    } else {
                        $otherElements[] = $element;
                    }
                }

                if ($structureElements) {
                    $structured = true;
                    $elementsService->eagerLoadElements($class, $structureElements, [['parent', ['status' => null]], ...$authors]);
                }

                if ($authors && $otherElements) {
                    $elementsService->eagerLoadElements($class, $otherElements, $authors);
                }
            }

            if ($structured && $elementsService->getIsCollectingCacheInfo()) {
                $elementsService->collectCacheTags(['element', "element::$class", "element::$class::*"]);
            }
        }
    }
}
