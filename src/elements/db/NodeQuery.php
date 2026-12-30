<?php
namespace verbb\navigation\elements\db;

use verbb\navigation\Navigation;
use verbb\navigation\deprecations\NodeQueryDeprecations;
use verbb\navigation\elements\Menu;
use verbb\navigation\elements\Node;
use verbb\navigation\models\MenuSettings;

use Craft;
use craft\db\Query;
use craft\elements\db\ElementQuery;
use craft\helpers\ArrayHelper;
use craft\helpers\Db;

class NodeQuery extends ElementQuery
{
    // Traits
    // =========================================================================

    use NodeQueryDeprecations;


    // Properties
    // =========================================================================

    public mixed $id = null;
    public mixed $elementId = null;
    public mixed $siteId = null;
    public mixed $menuId = null;
    public mixed $enabled = true;
    public mixed $type = null;
    public mixed $classes = null;
    public mixed $customAttributes = null;
    public mixed $data = null;
    public mixed $urlSuffix = null;
    public mixed $newWindow = false;
    public mixed $element = null;
    public mixed $handle = null;
    public mixed $hasUrl = false;
    public bool $withLinkedElements = false;
    public ?bool $withNodeHierarchy = null;
    public bool $withMenu = false;
    public ?bool $withProjectedChildren = null;
    public bool $includePendingProjections = false;
    public bool $internalReadFetch = false;
    public bool $bypassReadCache = false;
    public bool $skipPostCacheProcessing = false;
    public bool $useNavigationCache = false;

    private bool $_fetchingOne = false;
    private mixed $_resolvedStructureId = null;


    // Public Methods
    // =========================================================================

    public function init(): void
    {
        if (!isset($this->withStructure)) {
            $this->withStructure = true;
        }

        parent::init();
    }

    public function all($db = null): array
    {
        if (!$this->bypassReadCache && Navigation::$plugin->getNavigationCache()->shouldCacheQuery($this)) {
            return Navigation::$plugin->getNodeRead()->fetchCachedAll($this);
        }

        return parent::all($db);
    }

    public function count($q = '*', $db = null): bool|int|string|null
    {
        // Craft counts nodes to name its own jobs for them, such as a queued resave, where an error would stop the rest of
        // the queue. Nodes can’t be loaded while Navigation is disabled, so the job itself still fails and can be retried.
        if (!Navigation::$plugin) {
            return 0;
        }

        return parent::count($q, $db);
    }

    /**
     * Craft restores `limit` before `populate()` runs for `one()`, so hierarchy wiring would treat the
     * single fetched row as the whole menu. Flag the read so it wires children like `limit(1)` does.
     */
    public function one($db = null): mixed
    {
        $fetchingOne = $this->_fetchingOne;
        $this->_fetchingOne = true;

        try {
            return parent::one($db);
        } finally {
            $this->_fetchingOne = $fetchingOne;
        }
    }

    public function isFetchingOne(): bool
    {
        return $this->_fetchingOne;
    }

    public function elementId($value): static
    {
        $this->elementId = $value;

        return $this;
    }

    public function menuId($value): static
    {
        $this->menuId = $value;

        return $this;
    }

    public function menu($value): static
    {
        if ($value instanceof MenuSettings || $value instanceof Menu) {
            $this->structureId = ($value->structureId ?: false);
            $this->menuId = $value->id;
        } elseif ($value !== null) {
            $this->handle($value);
        } else {
            $this->menuId = null;
            $this->handle = null;
        }

        return $this;
    }

    public function type($value): static
    {
        $this->type = $value;

        return $this;
    }

    public function element($value): static
    {
        $this->element = $value;

        return $this;
    }

    public function handle($value): static
    {
        $this->handle = $value;

        return $this;
    }

    public function menuHandle($value): static
    {
        return $this->handle($value);
    }

    public function hasUrl(bool $value = true): static
    {
        $this->hasUrl = $value;

        return $this;
    }

    /**
     * Batch-hydrates linked Craft elements after the node query executes.
     */
    public function withLinkedElements(bool $value = true): static
    {
        $this->withLinkedElements = $value;

        return $this;
    }

    /**
     * Wires parent/child relationships in memory after the node query executes.
     *
     * Pass `false` to opt out. Omit the argument (default null) for smart auto on nav-scoped front-end reads.
     */
    public function withNodeHierarchy(?bool $value = true): static
    {
        $this->withNodeHierarchy = $value;

        return $this;
    }

    /**
     * Opts this query into plugin tree caching when cache mode is `manual`.
     */
    public function withNavigationCache(bool $value = true): static
    {
        $this->useNavigationCache = $value;

        return $this;
    }

    /**
     * Batch-hydrates the parent Menu element (including custom fields) after the node query executes.
     */
    public function withMenu(bool $value = true): static
    {
        $this->withMenu = $value;

        return $this;
    }

    /**
     * Wires read-time Dynamic projections into hierarchy output.
     *
     * Pass `false` to skip projected children. Omit the argument (default null) to include projections.
     */
    public function withProjectedChildren(?bool $value = true): static
    {
        $this->withProjectedChildren = $value;

        return $this;
    }

    /**
     * Include disabled/pending sources in Dynamic projections (preview / explicit opt-in).
     * Bypasses the public tree cache — do not use for public front-end reads.
     */
    public function includePendingProjections(bool $value = true): static
    {
        $this->includePendingProjections = $value;

        return $this;
    }

    public function shouldProjectChildren(): bool
    {
        return $this->withProjectedChildren !== false;
    }

    public function shouldWireNodeHierarchy(): bool
    {
        if ($this->withNodeHierarchy === false) {
            return false;
        }

        if ($this->withNodeHierarchy === true) {
            return true;
        }

        if ($this->internalReadFetch) {
            return false;
        }

        if (Craft::$app->getRequest()->getIsCpRequest()) {
            return false;
        }

        if (Craft::$app->getRequest()->getIsConsoleRequest()) {
            return false;
        }

        return (bool)($this->menuId || $this->handle);
    }

    // We set the active state on each node, however it gets trickier when trying to do things like settings the active
    // state when a child is active, which involves firing off additional element queries for each node's children,
    // which quickly blow out queries. So instead, do this when the elements are populated
    public function populate($rows): array
    {
        // Craft uses array queries internally when resolving GraphQL eager loads.
        if ($this->asArray) {
            foreach ($rows as &$row) {
                // These rows may subsequently be passed to Craft's element factory.
                foreach (['nodeSiteUrl' => 'url', 'nodeSiteUrlSuffix' => 'urlSuffix', 'nodeSiteLinkedElementSiteId' => 'linkedElementSiteId'] as $column => $attribute) {
                    if (array_key_exists($column, $row)) {
                        $row[$attribute] = $row[$column];
                        unset($row[$column]);
                    }
                }
            }

            unset($row);

            return parent::populate($rows);
        }

        // Key by node + site so site('*') batches do not overwrite locale-specific link data.
        $siteDataByNodeSite = [];

        foreach ($rows as &$row) {
            $nodeId = (int)$row['id'];
            $siteId = (int)($row['siteId'] ?? 0);
            $siteDataByNodeSite[$nodeId . ':' . $siteId] = [
                'url' => $row['nodeSiteUrl'] ?? null,
                'urlSuffix' => $row['nodeSiteUrlSuffix'] ?? null,
                'linkedElementSiteId' => $row['nodeSiteLinkedElementSiteId'] ?? null,
                'elementUrl' => $row['elementUrl'] ?? null,
            ];

            unset(
                $row['nodeSiteUrl'],
                $row['nodeSiteUrlSuffix'],
                $row['nodeSiteLinkedElementSiteId'],
                $row['elementUrl'],
            );
        }

        unset($row);

        // Hierarchy/projection traversal needs an ordered list. Apply caller keys only afterward.
        $indexBy = $this->indexBy;
        $this->indexBy = null;

        try {
            $rows = parent::populate($rows);
        } finally {
            $this->indexBy = $indexBy;
        }

        if ($rows) {
            foreach ($rows as $node) {
                $data = $siteDataByNodeSite[$node->id . ':' . (int)$node->siteId]
                    ?? $siteDataByNodeSite[$node->id . ':0']
                    ?? null;

                if (!$data) {
                    continue;
                }

                if ($data['url'] !== null) {
                    $node->setUrl($data['url']);
                }

                if ($data['urlSuffix'] !== null) {
                    $node->urlSuffix = $data['urlSuffix'];
                }

                if ($data['linkedElementSiteId']) {
                    $node->setElementSiteId($data['linkedElementSiteId']);
                }

                if ($data['elementUrl'] !== null) {
                    $node->setElementUrl($data['elementUrl']);
                }
            }
        }

        Navigation::$plugin->getNodeRead()->deferLinkedElements($rows);
        Navigation::$plugin->getNodeRead()->deferMenus($rows);

        if ($this->shouldWireNodeHierarchy()) {
            $rows = Navigation::$plugin->getNodeRead()->assembleNodeHierarchyForQueryResult(
                $this,
                $rows,
                $this->withLinkedElements,
                $this->shouldProjectChildren(),
            );
        } elseif ($this->withLinkedElements) {
            Navigation::$plugin->getNodeRead()->eagerLoadLinkedElements($rows);
        }

        if ($this->withMenu) {
            Navigation::$plugin->getNodeRead()->eagerLoadMenus($rows);
        }

        if (!$this->skipPostCacheProcessing && !Craft::$app->getRequest()->getIsCpRequest()) {
            Navigation::$plugin->getActiveMatcher()->resolve($rows);

            if ($this->shouldProjectChildren()) {
                Navigation::$plugin->getActiveMatcher()->resolveProjections($rows);
            }
        }

        return $indexBy !== null ? ArrayHelper::index($rows, $indexBy) : $rows;
    }


    // Protected Methods
    // =========================================================================

    protected function statusCondition(string $status): mixed
    {
        $condition = parent::statusCondition($status);

        if ($status !== Node::STATUS_ENABLED) {
            return $condition;
        }

        // Disabling a menu site does not immediately remove its stored node
        // variants. Public reads must respect the menu setting before resaves run;
        // status(null) still exposes those rows to internal lifecycle operations.
        $enabledMenuSite = (new Query())
            ->select('id')
            ->from('{{%navigation_menus_sites}} menu_sites')
            ->where('[[menu_sites.menuId]] = [[navigation_nodes.menuId]]')
            ->andWhere('[[menu_sites.siteId]] = [[elements_sites.siteId]]')
            ->andWhere(['menu_sites.enabled' => true]);

        return ['and', $condition, ['exists', $enabledMenuSite]];
    }

    protected function beforePrepare(): bool
    {
        // A structure resolved for an earlier execution mustn't follow the query to another menu.
        if ($this->_resolvedStructureId !== null && $this->structureId === $this->_resolvedStructureId) {
            $this->structureId = null;
        }

        $this->_resolvedStructureId = null;

        // Scope the structure join to the menu's structure, like EntryQuery does for sections.
        if (!isset($this->structureId) && $this->withStructure !== false) {
            $menu = null;

            if (is_string($this->handle) && $this->handle !== '' && !str_contains($this->handle, '*')) {
                $menu = Navigation::$plugin->getMenus()->getMenuByHandle($this->handle);
            } elseif (is_scalar($this->menuId) && ctype_digit((string)$this->menuId)) {
                $menu = Navigation::$plugin->getMenus()->getMenuById((int)$this->menuId);
            }

            if ($menu?->structureId) {
                $this->structureId = $this->_resolvedStructureId = $menu->structureId;
            }
        }

        $this->joinElementTable('navigation_nodes');
        $this->subQuery->innerJoin('{{%navigation_menus}} navigation_menus', '[[navigation_nodes.menuId]] = [[navigation_menus.id]]');

        $this->query->select([
            'navigation_nodes.id',
            'navigation_nodes.elementId',
            'navigation_nodes.menuId',
            'navigation_nodes.type',
            'navigation_nodes.classes',
            'navigation_nodes.newWindow',
            'navigation_nodes.customAttributes',
            'navigation_nodes.data',
            'navigation_nodes.deletedWithMenu',
            'node_sites.url AS nodeSiteUrl',
            'node_sites.urlSuffix AS nodeSiteUrlSuffix',
            'node_sites.linkedElementSiteId AS nodeSiteLinkedElementSiteId',
            'element_item_sites.uri AS elementUrl',
        ]);

        if ($this->id) {
            $this->subQuery->andWhere(Db::parseParam('navigation_nodes.id', $this->id));
        }

        if ($this->elementId) {
            $this->subQuery->andWhere(Db::parseParam('navigation_nodes.elementId', $this->elementId));
        }

        if ($this->menuId) {
            $this->subQuery->andWhere(Db::parseParam('navigation_nodes.menuId', $this->menuId));
        }

        if ($this->type) {
            $this->subQuery->andWhere(Db::parseParam('navigation_nodes.type', $this->type));
        }

        if ($this->classes) {
            $this->subQuery->andWhere(Db::parseParam('navigation_nodes.classes', $this->classes));
        }

        if ($this->urlSuffix) {
            $this->subQuery->andWhere(Db::parseParam('node_sites.urlSuffix', $this->urlSuffix));
        }

        if ($this->customAttributes) {
            $this->subQuery->andWhere(Db::parseParam('navigation_nodes.customAttributes', $this->customAttributes));
        }

        if ($this->data) {
            $this->subQuery->andWhere(Db::parseParam('navigation_nodes.data', $this->data));
        }

        if ($this->newWindow) {
            $this->subQuery->andWhere(Db::parseParam('navigation_nodes.newWindow', $this->newWindow));
        }

        if ($this->handle) {
            $this->subQuery->andWhere(Db::parseParam('navigation_menus.handle', $this->handle));
        }

        if ($this->hasUrl) {
            $this->subQuery->andWhere(['or',
                ['not', ['navigation_nodes.elementId' => null]],
                ['and', ['not', ['node_sites.url' => null]], ['not', ['node_sites.url' => '']]],
            ]);
        }

        if (!parent::beforePrepare()) {
            return false;
        }

        $this->query->leftJoin(
            '{{%navigation_nodes_sites}} node_sites',
            '[[node_sites.nodeId]] = [[navigation_nodes.id]] AND [[node_sites.siteId]] = [[elements_sites.siteId]]',
        );

        return true;
    }

    protected function afterPrepare(): bool
    {
        // Without a single menu, Craft joins structure rows from every structure on the site, and
        // MySQL can then read them all. A node only belongs to its own menu's structure.
        if (!$this->structureId) {
            foreach ($this->subQuery->join ?? [] as $i => $join) {
                if (is_array($join[1] ?? null) && isset($join[1]['structureelements'])) {
                    $this->subQuery->join[$i][2] = ['and', $join[2], '[[structureelements.structureId]] = [[navigation_menus.structureId]]'];
                }
            }
        }

        // Craft has now joined elements_sites into the filtering subquery. Correlate
        // each locale here as well as in hydration, including site('*') and site arrays.
        $this->subQuery->leftJoin(
            '{{%navigation_nodes_sites}} node_sites',
            '[[node_sites.nodeId]] = [[navigation_nodes.id]] AND [[node_sites.siteId]] = [[elements_sites.siteId]]',
        );

        $this->query->leftJoin(
            '{{%elements_sites}} element_item_sites',
            '[[navigation_nodes.elementId]] = [[element_item_sites.elementId]] AND [[element_item_sites.siteId]] = COALESCE([[node_sites.linkedElementSiteId]], [[elements_sites.siteId]])',
        );

        return parent::afterPrepare();
    }

}
