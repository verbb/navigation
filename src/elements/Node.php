<?php
namespace verbb\navigation\elements;

use verbb\navigation\Navigation;
use verbb\navigation\base\ElementNodeType;
use verbb\navigation\deprecations\NodeDeprecations;
use verbb\navigation\elementactions\Restore;
use verbb\navigation\elementactions\StageDelete;
use verbb\navigation\elementactions\UnstageDelete;
use verbb\navigation\elements\conditions\NodeCondition;
use verbb\navigation\elements\db\NodeQuery;
use verbb\navigation\elements\Menu;
use verbb\navigation\events\NodeActiveEvent;
use verbb\navigation\helpers\DynamicProjectionSettings;
use verbb\navigation\helpers\MenuAuth;
use verbb\navigation\helpers\NodeOutputSafety;
use verbb\navigation\helpers\NodeTypeHelper;
use verbb\navigation\helpers\StructureLimits;
use verbb\navigation\models\MenuSettings;
use verbb\navigation\models\NodeActiveState;
use verbb\navigation\models\ProjectedNode;
use verbb\navigation\models\Settings;
use verbb\navigation\nodetypes\Custom;
use verbb\navigation\nodetypes\GroupColumn;
use verbb\navigation\nodetypes\Passive;
use verbb\navigation\nodetypes\Site as SiteNodeType;
use verbb\navigation\records\Node as NodeRecord;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\base\Field;
use craft\controllers\ElementIndexesController;
use craft\db\Query;
use craft\elements\actions\Delete;
use craft\elements\actions\Duplicate;
use craft\elements\actions\Edit;
use craft\elements\actions\SetStatus;
use craft\elements\conditions\ElementConditionInterface;
use craft\elements\db\EagerLoadPlan;
use craft\elements\db\ElementQuery;
use craft\elements\db\ElementQueryInterface;
use craft\elements\ElementCollection;
use craft\elements\User;
use craft\enums\Color;
use craft\errors\UnsupportedSiteException;
use craft\helpers\ArrayHelper;
use craft\helpers\Cp;
use craft\helpers\Db;
use craft\helpers\ElementHelper;
use craft\helpers\Html;
use craft\helpers\StringHelper;
use craft\helpers\Template;
use craft\helpers\UrlHelper;
use craft\models\FieldLayout;
use craft\models\Site;
use craft\services\Structures;

use yii\base\Event;
use yii\base\InvalidConfigException;
use yii\base\UserException;
use yii\helpers\BaseHtml;
use yii\validators\Validator;

use Stringable;
use Throwable;

use Twig\Markup;

class Node extends Element
{
    // Static Methods
    // =========================================================================

    public static function displayName(): string
    {
        // Craft’s own jobs, such as a queued resave, use this in their names, where an error would stop the rest of the queue.
        // Navigation’s translations aren’t available while it’s disabled.
        return Navigation::$plugin ? Craft::t('navigation', 'Node') : 'Node';
    }

    public static function pluralDisplayName(): string
    {
        return Navigation::$plugin ? Craft::t('navigation', 'Nodes') : 'Nodes';
    }

    public static function refHandle(): ?string
    {
        return 'node';
    }

    public static function trackChanges(): bool
    {
        return true;
    }

    public static function hasDrafts(): bool
    {
        return true;
    }

    public static function hasTitles(): bool
    {
        return true;
    }

    public static function hasUris(): bool
    {
        return false;
    }

    public static function isLocalized(): bool
    {
        return true;
    }

    public static function hasStatuses(): bool
    {
        return true;
    }

    public static function find(): NodeQuery
    {
        return new NodeQuery(static::class);
    }

    public static function createCondition(): ElementConditionInterface
    {
        return Craft::createObject(NodeCondition::class, [static::class]);
    }

    public static function gqlTypeNameByContext(mixed $context): string
    {
        return $context->handle . '_Node';
    }

    public static function gqlScopesByContext(mixed $context): array
    {
        return ['navigationMenus.' . $context->uid];
    }

    public static function statuses(): array
    {
        return array_merge(parent::statuses(), [
            // Label + Color so Craft’s default sidebar Status row (dot + text) spaces correctly.
            self::STATUS_PENDING_ADD => [
                'label' => Craft::t('navigation', 'Pending'),
                'color' => Color::Orange,
            ],
            self::STATUS_PENDING_DELETE => [
                'label' => Craft::t('navigation', 'Pending deletion'),
                'color' => Color::Red,
            ],
            self::STATUS_PENDING_EDIT => [
                'label' => Craft::t('navigation', 'Pending edit'),
                'color' => Color::Sky,
            ],
        ]);
    }

    protected static function defineSources(string $context): array
    {
        $sources = [];

        $navs = Navigation::$plugin->getMenus()->getEditableMenus();

        foreach ($navs as $nav) {
            // Structure UI (handles, nesting) whenever the user can manage the menu.
            // Deferred vs live persistence is handled in JS (DeferredStructureTableSorter).
            $structureEditable = Craft::$app->getUser()->checkPermission("navigation-manageMenu:$nav->uid");

            $sources[] = [
                'key' => 'menu:' . $nav->uid,
                'label' => Craft::t('site', $nav->name),
                'data' => ['handle' => $nav->handle],
                'criteria' => ['menuId' => $nav->id],
                'structureId' => $nav->structureId,
                'structureEditable' => $structureEditable,
            ];
        }

        return $sources;
    }

    protected static function defineFieldLayouts(?string $source): array
    {
        if ($source === null || $source === '*') {
            // Craft uses the unscoped layouts for eager loading, GraphQL, and conditions.
            // They describe the element type, so front-end user permissions must not filter them.
            $navs = Navigation::$plugin->getMenus()->getAllMenus();
        } else {
            $navs = [];

            if (preg_match('/^(?:nav|menu):(.+)$/', $source, $matches)) {
                $nav = Navigation::$plugin->getMenus()->getMenuByUid($matches[1]);

                if ($nav) {
                    $navs[] = $nav;
                }
            }
        }

        return array_map(fn(MenuSettings $nav) => $nav->getFieldLayout(), $navs);
    }

    protected static function defineSortOptions(): array
    {
        // We must override the sort options, otherwise any in `defineTableAttributes` will be added.
        // We really only want a structure sort option, and disallow users from changing, but we run
        // into issues when viewing trashed nodes, which have no structure. Thus, we need at least another option.
        return [
            'id' => Craft::t('app', 'ID'),
        ];
    }

    protected static function defineTableAttributes(): array
    {
        return [
            'typeLabel' => ['label' => Craft::t('app', 'Type')],
        ];
    }

    protected static function defineDefaultTableAttributes(string $source): array
    {
        // These are static and cannot be customised by users
        return [
            'typeLabel',
        ];
    }

    protected static function defineActions(string $source): array
    {
        // Get the selected site
        $controller = Craft::$app->controller;

        if ($controller instanceof ElementIndexesController) {
            /* @var ElementQuery $elementQuery */
            $elementQuery = $controller->getElementQuery();
        } else {
            $elementQuery = null;
        }

        // Get the group we need to check permissions on
        if (preg_match('/^(?:nav|menu):(\d+)$/', $source, $matches)) {
            $nav = Navigation::$plugin->getMenus()->getMenuById($matches[1]);
        } elseif (preg_match('/^(?:nav|menu):(.+)$/', $source, $matches)) {
            $nav = Navigation::$plugin->getMenus()->getMenuByUid($matches[1]);
        }

        // Now figure out what we can do with it
        $actions = [];
        $elementsService = Craft::$app->getElements();

        if ($nav !== null) {
            // Set Status
            $actions[] = SetStatus::class;

            // Edit
            $actions[] = $elementsService->createAction([
                'type' => Edit::class,
                'label' => Craft::t('app', 'Edit node'),
            ]);

            // Duplicate
            $actions[] = Duplicate::class;

            if ($nav->maxLevels != 1) {
                $actions[] = [
                    'type' => Duplicate::class,
                    'deep' => true,
                ];
            }

            // Delete
            if (self::_useBuilderStaging($source)) {
                $actions[] = StageDelete::class;

                if ($nav->maxLevels != 1) {
                    $actions[] = [
                        'type' => StageDelete::class,
                        'withDescendants' => true,
                    ];
                }

                $actions[] = UnstageDelete::class;
            } else {
                $actions[] = Delete::class;

                if ($nav->maxLevels != 1) {
                    $actions[] = [
                        'type' => Delete::class,
                        'withDescendants' => true,
                    ];
                }
            }
        }

        // Restore
        $actions[] = $elementsService->createAction([
            'type' => Restore::class,
            'successMessage' => Craft::t('app', 'Nodes restored.'),
            'partialSuccessMessage' => Craft::t('app', 'Some nodes restored.'),
            'failMessage' => Craft::t('app', 'Nodes not restored.'),
        ]);

        return $actions;
    }

    private static function _useBuilderStaging(?string $source): bool
    {
        if (!Navigation::$plugin->getBuildSessions()->isStagingEnabled()) {
            return false;
        }

        if (!Craft::$app->getRequest()->getIsCpRequest()) {
            return false;
        }

        // Menu builder index always uses a menu:/nav: source key.
        return $source !== null && preg_match('/^(?:nav|menu):/', $source);
    }


    // Constants
    // =========================================================================

    public const EVENT_NODE_ACTIVE = 'modifyNodeActive';

    /** Internal builder flag — node was bulk-added and awaits Publish menu. */
    public const PENDING_PUBLISH_DATA_KEY = '_pendingPublish';

    /** Internal builder flag — node is staged for deletion until Publish menu. */
    public const PENDING_DELETE_DATA_KEY = '_pendingDelete';

    /** Stored enabled state to restore when unstaging or recovering orphaned pending deletes. */
    public const PENDING_DELETE_STATE_DATA_KEY = '_pendingDeleteState';

    /** Internal builder flag — node has staged slide-out edits (4.2). */
    public const PENDING_EDIT_DATA_KEY = '_pendingEdit';

    /** Node was auto-disabled because its linked Craft element was soft-deleted. */
    public const LINKED_ELEMENT_DISABLED_DATA_KEY = '_linkedElementDisabled';

    /** Stored enabled state to restore when the linked element is restored. */
    public const LINKED_ELEMENT_DISABLED_STATE_DATA_KEY = '_linkedElementDisabledState';

    /** Locales explicitly disabled before their linked source was disabled. */
    public const LINKED_ELEMENT_STATUS_OVERRIDE_DATA_KEY = '_linkedElementStatusOverride';

    public const ENABLED_FOR_PROPAGATED_SITES_DATA_KEY = 'enabledForPropagatedSites';

    public const STATUS_PENDING_ADD = 'pending-add';
    public const STATUS_PENDING_DELETE = 'pending-delete';
    public const STATUS_PENDING_EDIT = 'pending-edit';


    // Traits
    // =========================================================================

    use NodeDeprecations {
        __get as private _getDeprecatedProperty;
    }


    // Properties
    // =========================================================================

    public ?int $id = null;
    public ?int $elementId = null;
    public ?int $siteId = null;
    public ?int $menuId = null;
    public ?string $type = null;
    public ?string $classes = null;
    public ?string $urlSuffix = null;
    public array $customAttributes = [];
    public array $data = [];
    public bool $newWindow = false;
    public ?string $uri = null;
    public ?bool $deletedWithMenu = false;

    private ?string $_url = null;
    private ?ElementInterface $_element = null;
    private bool $_elementResolved = false;
    private int $_elementAssignmentVersion = 0;
    private ?array $_resolvedElementIdentity = null;
    private array $_nodeTypes = [];
    private ?string $_elementUrl = null;
    private ?NodeActiveState $_activeState = null;
    private bool $_activeStateResolved = false;
    private ?int $_linkedElementSiteId = null;
    private ?Menu $_eagerLoadedMenu = null;
    private bool $_eagerLoadedMenuResolved = false;
    private ?array $_eagerLoadedMenuFor = null;
    private ?array $_limitTreeBeforeDelete = null;
    // Read-time Dynamic projections — kept off Craft's ElementCollection so
    // getEagerLoadedElements() never runs setNextPrev across Node ↔ ProjectedNode.
    private array $_projectedChildren = [];


    // Public Methods
    // =========================================================================

    public function __get($name)
    {
        // Craft returns eager-loaded elements before checking the component getter,
        // so projected children must explicitly pass through our merged collection.
        if ($name === 'children' && $this->_projectedChildren !== []) {
            return $this->getChildren();
        }

        return $this->_getDeprecatedProperty($name);
    }

    public function getIsPendingPublish(): bool
    {
        return !empty($this->data[self::PENDING_PUBLISH_DATA_KEY]);
    }

    public function setPendingPublish(bool $value = true): void
    {
        if ($value) {
            $this->data[self::PENDING_PUBLISH_DATA_KEY] = true;
        } else {
            unset($this->data[self::PENDING_PUBLISH_DATA_KEY]);
        }
    }

    public function clearPendingPublish(): void
    {
        $this->setPendingPublish(false);
    }

    public function getIsPendingDelete(): bool
    {
        return !empty($this->data[self::PENDING_DELETE_DATA_KEY]);
    }

    public function setPendingDelete(bool $value = true): void
    {
        if ($value) {
            $this->data[self::PENDING_DELETE_DATA_KEY] = true;
        } else {
            unset($this->data[self::PENDING_DELETE_DATA_KEY]);
        }
    }

    public function clearPendingDelete(): void
    {
        $this->setPendingDelete(false);
        unset($this->data[self::PENDING_DELETE_STATE_DATA_KEY]);
    }

    public function getPendingDeleteRestoreState(): array
    {
        $state = $this->data[self::PENDING_DELETE_STATE_DATA_KEY] ?? null;

        if (is_array($state)) {
            return [
                'enabled' => (bool)($state['enabled'] ?? true),
                'enabledForSite' => (bool)($state['enabledForSite'] ?? true),
                'restoreEnabledState' => (bool)($state['restoreEnabledState'] ?? true),
            ];
        }

        return [
            'enabled' => true,
            'enabledForSite' => true,
            'restoreEnabledState' => true,
        ];
    }

    public function setPendingDeleteRestoreState(bool $enabled, bool $enabledForSite, bool $restoreEnabledState = true): void
    {
        $this->data[self::PENDING_DELETE_STATE_DATA_KEY] = [
            'enabled' => $enabled,
            'enabledForSite' => $enabledForSite,
            'restoreEnabledState' => $restoreEnabledState,
        ];
    }

    public function getIsPendingEdit(): bool
    {
        return !empty($this->data[self::PENDING_EDIT_DATA_KEY]);
    }

    public function setPendingEdit(bool $value = true): void
    {
        if ($value) {
            $this->data[self::PENDING_EDIT_DATA_KEY] = true;
        } else {
            unset($this->data[self::PENDING_EDIT_DATA_KEY]);
        }
    }

    public function clearPendingEdit(): void
    {
        $this->setPendingEdit(false);
    }

    public function getIsDisabledByLinkedElement(): bool
    {
        $state = $this->data[self::LINKED_ELEMENT_DISABLED_STATE_DATA_KEY] ?? [];

        if (isset($state['sites'])) {
            return isset($state['sites'][$this->siteId]);
        }

        return !empty($this->data[self::LINKED_ELEMENT_DISABLED_DATA_KEY]);
    }

    public function setDisabledByLinkedElement(bool $value = true): void
    {
        if ($value) {
            $this->data[self::LINKED_ELEMENT_DISABLED_DATA_KEY] = true;
        } else {
            unset($this->data[self::LINKED_ELEMENT_DISABLED_DATA_KEY]);
        }
    }

    public function getLinkedElementDisabledRestoreState(): array
    {
        $state = $this->data[self::LINKED_ELEMENT_DISABLED_STATE_DATA_KEY] ?? null;

        if (isset($state['sites'])) {
            $state = $state['sites'][$this->siteId] ?? null;
        }

        if (is_array($state)) {
            return [
                'enabled' => (bool)($state['enabled'] ?? true),
                'enabledForSite' => (bool)($state['enabledForSite'] ?? true),
                'linkedElementEnabled' => isset($state['linkedElementEnabled']) ? (bool)$state['linkedElementEnabled'] : null,
            ];
        }

        return [
            'enabled' => true,
            'enabledForSite' => true,
            'linkedElementEnabled' => null,
        ];
    }

    public function setLinkedElementDisabledRestoreState(bool $enabled, bool $enabledForSite, ?bool $linkedElementEnabled = null): void
    {
        // Node data is shared across sites; keep each localized enabled state separately.
        $state = $this->data[self::LINKED_ELEMENT_DISABLED_STATE_DATA_KEY] ?? [];
        $sites = is_array($state['sites'] ?? null) ? $state['sites'] : [];
        $sites[$this->siteId] = [
            'enabled' => $enabled,
            'enabledForSite' => $enabledForSite,
        ];

        // The linked element's status on this site when it was removed, so its status when it
        // returns can be synced as a change from that.
        if ($linkedElementEnabled !== null) {
            $sites[$this->siteId]['linkedElementEnabled'] = $linkedElementEnabled;
        }

        $this->data[self::LINKED_ELEMENT_DISABLED_STATE_DATA_KEY] = ['sites' => $sites];
    }

    public function clearLinkedElementDisabledState(): void
    {
        $state = $this->data[self::LINKED_ELEMENT_DISABLED_STATE_DATA_KEY] ?? [];

        if (isset($state['sites'])) {
            unset($state['sites'][$this->siteId]);

            // Restoring content also ends its deletion state for menu locales
            // that Craft has since removed. Do not copy stale flags into a locale
            // if it is later re-enabled and propagated from this node.
            $supportedSiteIds = $this->getMenuSettings()->getSiteIds();

            foreach (array_keys($state['sites']) as $siteId) {
                if (!in_array((int)$siteId, $supportedSiteIds, true)) {
                    unset($state['sites'][$siteId]);
                }
            }

            if ($state['sites']) {
                $this->data[self::LINKED_ELEMENT_DISABLED_STATE_DATA_KEY] = $state;

                return;
            }
        }

        $this->setDisabledByLinkedElement(false);
        unset($this->data[self::LINKED_ELEMENT_DISABLED_STATE_DATA_KEY]);
    }

    public function createAnother(): ?self
    {
        $nav = $this->getMenuSettings();

        $node = Craft::createObject([
            'class' => self::class,
            'menuId' => $this->menuId,
            'siteId' => $this->siteId,
        ]);

        $node->enabled = $this->enabled;
        $node->setEnabledForSite($this->getEnabledForSite());

        // Structure parent
        if ($nav->maxLevels !== 1) {
            $node->setParentId($this->getParentId());
        }

        return $node;
    }

    public function canView(User $user): bool
    {
        return $this->_userCanManageMenu($user);
    }

    public function canSave(User $user): bool
    {
        if ($this->getIsPendingDelete() && Navigation::$plugin->getBuildSessions()->isStagingEnabled()) {
            return false;
        }

        return MenuAuth::canAuthorNode($user, $this);
    }

    public function canDuplicate(User $user): bool
    {
        if ($this->getIsPendingDelete() && Navigation::$plugin->getBuildSessions()->isStagingEnabled()) {
            return false;
        }

        return MenuAuth::canAuthorNode($user, $this);
    }

    public function canDelete(User $user): bool
    {
        if ($this->getIsPendingDelete() && Navigation::$plugin->getBuildSessions()->isStagingEnabled()) {
            return false;
        }

        return $this->_userCanManageMenu($user)
            && Navigation::$plugin->getBuildSessions()->canAuthorPendingNode($this, (int)$user->id);
    }

    public function canCreateDrafts(User $user): bool
    {
        return $this->_userCanManageMenu($user)
            && Navigation::$plugin->getBuildSessions()->canAuthorPendingNode($this, (int)$user->id);
    }

    public function getStatus(): ?string
    {
        if ($this->getIsPendingPublish() && !$this->getIsDraft()) {
            return self::STATUS_PENDING_ADD;
        }

        if ($this->getIsPendingDelete() && !$this->getIsDraft()) {
            return self::STATUS_PENDING_DELETE;
        }

        if ($this->getIsPendingEdit() && !$this->getIsDraft()) {
            return self::STATUS_PENDING_EDIT;
        }

        return parent::getStatus();
    }

    public function getElement(): ?ElementInterface
    {
        if ($this->hasResolvedElement()) {
            return $this->_element;
        }

        $nodeType = $this->nodeType();
        $this->_element = null;
        $this->_elementResolved = true;
        $this->_resolvedElementIdentity = [$this->type, $this->elementId, $this->getElementSiteId()];

        // To prevent potentially nasty errors, check if this node is an appropriate element node type
        // Otherwise, in some rare scenarios where there's elementId info for a node, but a non-element node type
        // this can really go bananas.
        if (!$this->elementId || !$this->isElement()) {
            return null;
        }

        if (!$nodeType instanceof ElementNodeType) {
            return null;
        }

        if (Navigation::$plugin->getNodeRead()->loadDeferredLinkedElements($this)) {
            // A hydration callback may have changed this node's selection during the batch.
            return $this->hasResolvedElement() ? $this->_element : $this->getElement();
        }

        $identity = [$this->type, $this->elementId, $this->getElementSiteId()];
        $assignmentVersion = $this->_elementAssignmentVersion;
        $element = Craft::$app->getElements()->getElementById(
            $this->elementId,
            $nodeType::getElementType(),
            $this->getElementSiteId(),
        );

        // Only a changed selection requires another lookup. Retrying an incompatible
        // assignment would invoke the same hydration callback indefinitely.
        if ($identity !== [$this->type, $this->elementId, $this->getElementSiteId()]) {
            return $this->getElement();
        }

        // Preserve compatible callback assignments, including an explicit null.
        if ($assignmentVersion !== $this->_elementAssignmentVersion && $this->hasResolvedElement()) {
            return $this->_element;
        }

        $this->setElement($element);

        return $this->_element;
    }

    public function hasResolvedElement(): bool
    {
        // Cache misses belong to a selection too; an editor may change the
        // type, ID or site after a missing/incompatible element was looked up.
        if (!$this->_elementResolved || $this->_resolvedElementIdentity !== [$this->type, $this->elementId, $this->getElementSiteId()]) {
            return false;
        }

        $nodeType = $this->nodeType();

        return $this->_element === null || (
            $nodeType instanceof ElementNodeType
            && $this->_element instanceof ($nodeType::getElementType())
            // Preview drafts and revisions can represent the selected canonical element.
            && ($this->elementId === $this->_element->id || $this->elementId === $this->_element->getCanonicalId())
        );
    }

    public function setElement($element = null): void
    {
        $this->_elementAssignmentVersion++;
        Navigation::$plugin->getNodeRead()->forgetDeferredLinkedElement($this);
        $this->_element = $element;
        $this->_elementResolved = true;
        $this->_resolvedElementIdentity = [$this->type, $this->elementId, $this->getElementSiteId()];
    }

    public function getElementSiteId(): ?int
    {
        if ($this->_linkedElementSiteId !== null) {
            return $this->_linkedElementSiteId;
        }

        if ($this->id && $this->siteId) {
            $settings = Navigation::$plugin->getNodeSites()->getSettings($this->id, $this->siteId);

            if ($settings?->linkedElementSiteId) {
                return $this->_linkedElementSiteId = $settings->linkedElementSiteId;
            }
        }

        return $this->siteId ?? Craft::$app->getSites()->getCurrentSite()->id;
    }

    public function setElementSiteId($value): void
    {
        $siteId = $value ? (int)$value : null;

        if ($this->_linkedElementSiteId !== $siteId) {
            $this->_element = null;
            $this->_elementResolved = false;
        }

        $this->_linkedElementSiteId = $siteId;
    }

    public function getElementSlug(): ?string
    {
        if ($element = $this->getElement()) {
            return $element->slug;
        }

        return '';
    }

    public function getCurrent(): bool
    {
        return Navigation::$plugin->getActiveMatcher()->isCurrent($this);
    }

    public function getActive($includeChildren = true): ?bool
    {
        $matcher = Navigation::$plugin->getActiveMatcher();
        $isActive = $includeChildren ? $matcher->isActive($this) : $matcher->isCurrent($this);

        // Allow plugins to modify this value
        $event = new NodeActiveEvent([
            'node' => $this,
            'isActive' => $isActive,
        ]);
        Event::trigger(static::class, self::EVENT_NODE_ACTIVE, $event);

        return $event->isActive;
    }

    public function getActiveState(): NodeActiveState
    {
        return $this->_activeState ?? new NodeActiveState();
    }

    public function hasResolvedActiveState(): bool
    {
        return $this->_activeStateResolved;
    }

    public function setActiveState(NodeActiveState $state): void
    {
        $this->_activeState = $state;
        $this->_activeStateResolved = true;
    }

    public function clearActiveState(): void
    {
        $this->_activeState = null;
        $this->_activeStateResolved = false;
    }

    public function getTag(): string
    {
        $nodeType = $this->nodeType();

        if ($nodeType) {
            return $nodeType::getTag();
        }

        return $this->getUrl() ? 'a' : 'span';
    }

    public function getMenu(): ?Menu
    {
        if ($this->menuId === null) {
            return null;
        }

        if (!$this->_hasEagerLoadedMenu()) {
            // Load the menu for every node from the same read at once, rather than one query per node.
            Navigation::$plugin->getNodeRead()->loadDeferredMenus($this);
        }

        if ($this->_hasEagerLoadedMenu()) {
            return $this->_eagerLoadedMenu;
        }

        $menu = Menu::find()
            ->id($this->menuId)
            ->siteId($this->siteId)
            ->status(null)
            ->one();

        $this->setEagerLoadedMenu($menu);

        return $menu;
    }

    public function setEagerLoadedMenu(?Menu $menu): void
    {
        $this->_eagerLoadedMenu = $menu;
        $this->_eagerLoadedMenuResolved = true;
        // A node moved to another menu or site, or a copy of it, must not reuse this menu.
        $this->_eagerLoadedMenuFor = [$this->menuId, $this->siteId];
    }

    /**
     * Attaches read-time Dynamic projections without putting them in Craft's
     * eager-loaded children collection (Element::$_nextElement is Element-typed).
     */
    public function setProjectedChildren(array $children): void
    {
        $this->_projectedChildren = array_values($children);
    }

    public function getProjectedChildren(): array
    {
        return $this->_projectedChildren;
    }

    public function setEagerLoadedElements(string $handle, array $elements, EagerLoadPlan $plan): void
    {
        parent::setEagerLoadedElements($handle, $elements, $plan);

        // Craft builds eager-loaded nodes (GraphQL children, `.with(['children'])`) outside NodeQuery::populate(),
        // so they would otherwise load their linked elements one query at a time.
        if ($plan->handle === 'children' || $plan->handle === 'descendants') {
            Navigation::$plugin->getNodeRead()->deferEagerLoadedLinkedElements($plan, $elements);
        }
    }

    /**
     * Merges stored structure children with Dynamic projections (stored first).
     */
    public function getChildren(): ElementQueryInterface|ElementCollection
    {
        $hasStored = $this->hasEagerLoadedElements('children');
        $hasProjected = $this->_projectedChildren !== [];

        if (!$hasStored && !$hasProjected) {
            return $this->getDescendants(1);
        }

        if ($hasStored && !$hasProjected) {
            return parent::getEagerLoadedElements('children') ?? $this->getDescendants(1);
        }

        $stored = $hasStored
            ? (parent::getEagerLoadedElements('children')?->all() ?? [])
            : [];

        $merged = DynamicProjectionSettings::mergeChildren($this, $stored, $this->_projectedChildren);
        $this->_wireMixedSiblingPointers($merged);

        return ElementCollection::make($merged);
    }

    public function getRawElementUrl(): ?string
    {
        return $this->_elementUrl;
    }

    public function hasActiveChild(): bool
    {
        return Navigation::$plugin->getActiveMatcher()->hasActiveChild($this);
    }

    public function getRawUrl(): ?string
    {
        return $this->_url;
    }

    public function getUrl($includeSuffix = true): ?string
    {
        if ($this->nodeType()) {
            $url = $this->nodeType()->getUrl();
        } elseif ($this->isElement()) {
            $url = $this->getElementUrl();
        } else {
            $url = $this->getRawUrl();
        }

        if ($this->urlSuffix && $includeSuffix) {
            $suffix = $this->urlSuffix;

            // A suffix can be a query string, such as `?ref=nav`. Craft's `?p=` URLs without pretty
            // URLs and its preview token already give the URL a query, where a second `?` would end
            // up in the last parameter's value. Join it with `&` instead. URLs that already have a
            // fragment are left as they were.
            if (str_starts_with($suffix, '?') && $url !== null && str_contains($url, '?') && !str_contains($url, '#')) {
                $suffix = '&' . substr($suffix, 1);
            }

            $url .= $suffix;
        }

        return NodeOutputSafety::sanitizeUrl($url);
    }

    /**
     * @inheritdoc
     */
    public function getPostEditUrl(): ?string
    {
        if (!$this->menuId) {
            return null;
        }

        $params = [];

        if (Craft::$app->getIsMultiSite()) {
            $site = Craft::$app->getSites()->getSiteById($this->siteId);

            if ($site) {
                $params['site'] = $site->handle;
            }
        }

        return UrlHelper::cpUrl('navigation/menus/build/' . $this->menuId, $params);
    }

    public function setUrl($value): void
    {
        if ($value === null || $value === '') {
            $this->_url = null;

            return;
        }

        // Leading/trailing whitespace breaks Craft CP’s `Html::_namespaceAttributes()` on preview
        // menu links (it splits `href` on whitespace; an empty first segment triggers a PHP notice).
        $trimmed = trim((string)$value);
        $this->_url = $trimmed !== '' ? $trimmed : null;
    }

    public function getElementUrl()
    {
        $siteId = $this->getElementSiteId();

        if (!$siteId || !Craft::$app->getSites()->getSiteById($siteId)) {
            return null;
        }

        if ($this->_elementUrl !== null) {
            $path = ($this->_elementUrl === '__home__') ? '' : $this->_elementUrl;

            return UrlHelper::siteUrl($path, null, null, $siteId);
        }

        $element = $this->getElement();

        return $element->url ?? null;
    }

    public function setElementUrl($value): void
    {
        $this->_elementUrl = $value;
    }

    public function getNodeUri(): string
    {
        $url = $this->getUrl();

        if ($url !== null && $url !== '') {
            $baseUrl = UrlHelper::siteUrl('', null, null, $this->siteId);
            $uri = str_starts_with($url, $baseUrl) ? substr($url, strlen($baseUrl)) : $url;

            return $this->_uriFromPathParam($uri);
        }

        return '';
    }

    public function getCustomLinkAttributes(): array
    {
        $object = $this->_getObject();
        $attributes = [];

        foreach ($this->customAttributes as $attribute) {
            $key = $attribute['attribute'] ?? null;
            $value = $attribute['value'] ?? null;

            if (!is_string($key) || $key === '') {
                continue;
            }

            $attributes[$key] = is_string($value)
                ? NodeOutputSafety::renderAuthorTemplate($value, $object)
                : $value;
        }

        $attributes = array_filter(
            NodeOutputSafety::filterCustomAttributes($attributes),
            static fn(mixed $value): bool => $value !== null && $value !== '' && $value !== false && $value !== [],
        );

        if (isset($attributes['class']) && !is_array($attributes['class'])) {
            $attributes['class'] = [$attributes['class']];
        }

        return $attributes;
    }

    public function getLinkAttributes($extraAttributes = null): Markup
    {
        $object = $this->_getObject();
        $tag = $this->getTag();

        $classes = $this->classes ? NodeOutputSafety::renderAuthorTemplate($this->classes, $object) : null;

        // Passive / group / Dynamic nodes use getTag() (span by default) and must not emit a blank href.
        $attributes = [
            'href' => $tag === 'a' ? $this->getUrl() : null,
            'target' => $this->newWindow ? '_blank' : null,
            'rel' => $this->newWindow ? 'noopener' : null,
            'class' => $classes,
        ];

        $attributes = array_merge($attributes, $this->getCustomLinkAttributes());

        // Preserve numeric values such as href="0" and tabindex="0".
        $hasValue = static fn(mixed $value): bool => $value !== null && $value !== '' && $value !== false && $value !== [];
        $attributes = array_filter($attributes, $hasValue);

        if (is_array($extraAttributes)) {
            foreach (array_filter($extraAttributes, $hasValue) as $name => $value) {
                // Passed classes and rel values add to the node's own, so a new window keeps `noopener`.
                // Yii renders a rel list as JSON, so rel is always joined. Any other attribute replaces the node's value.
                $attributes[$name] = ($name === 'class' && isset($attributes[$name])) || $name === 'rel'
                    ? self::_mergeAttributeTokens($attributes[$name] ?? null, $value)
                    : $value;
            }
        }

        return Template::raw(BaseHtml::renderTagAttributes($attributes));
    }

    public function getLink($attributes = null): ?Markup
    {
        $tag = $this->getTag() ?: 'a';

        return Template::raw('<' . $tag . ' ' . $this->getLinkAttributes($attributes) . '>' . Html::encode($this->__toString()) . '</' . $tag . '>');
    }

    public function getTarget(): string
    {
        return $this->newWindow ? '_blank' : '';
    }

    // Don't use `getNodeType()` due to an infinite loop issue, when appling this to registered nodes
    public function nodeType()
    {
        $typeClass = NodeTypeHelper::resolveTypeClass($this->type) ?? $this->type;

        $_nodeType = $this->_nodeTypes[$typeClass] ?? null;

        if ($_nodeType != null) {
            $_nodeType->node = $this;

            return $_nodeType;
        }

        $registeredNodeTypes = Navigation::$plugin->getNodeTypes()->getRegisteredNodeTypes();

        foreach ($registeredNodeTypes as $registeredNodeType) {
            if ($typeClass === $registeredNodeType::class) {
                $registeredNodeType->node = $this;

                return $this->_nodeTypes[$typeClass] = $registeredNodeType;
            }
        }

        return null;
    }

    public function getTypeLabel()
    {
        try {
            $nodeType = $this->nodeType();

            if ($nodeType instanceof ElementNodeType) {
                return Craft::t('site', $nodeType::getElementType()::displayName());
            }

            if ($nodeType) {
                return $nodeType->getTypeLabel();
            }

            if (class_exists($this->type)) {
                return $this->type::displayName();
            }
        } catch (Throwable $e) {
            // This will throw an error if the class exists, but the plugin disabled/uninstalled,
            // despite the check with `class_exists()`
        }

        $classNameParts = explode('\\', $this->type);

        return array_pop($classNameParts);
    }

    public function getTypeLabelHtml(): string
    {
        $classNameParts = explode('\\', $this->type);
        $className = array_pop($classNameParts);
        $hexColor = $this->getTypeColorHex();

        $style = sprintf(
            '--node-type-color: %s; --node-type-text-color: %s;',
            NodeTypeHelper::rgbTriplet($hexColor),
            NodeTypeHelper::accessibleTextColorRgb($hexColor, 0.1),
        );

        $type = 'node-type-' . StringHelper::toKebabCase($className);
        $item = Html::tag('span', Html::encode($this->getTypeLabel()), ['class' => $type, 'title' => $this->url]);

        return Html::tag('div', $item, ['class' => 'node-type', 'style' => $style]);
    }

    public function getTypeColor(): string
    {
        return NodeTypeHelper::rgbTriplet($this->getTypeColorHex());
    }

    public function getTypeColorHex(): string
    {
        $color = '#888888';

        try {
            $nodeType = $this->nodeType();

            if ($nodeType) {
                $color = $nodeType::getColor();
            } elseif (class_exists($this->type)) {
                $color = $this->type::getColor();
            }
        } catch (Throwable $e) {
        }

        return $color;
    }

    public function isElement(): bool
    {
        return $this->nodeType() instanceof ElementNodeType;
    }

    public function isCustom(): bool
    {
        return $this->type === Custom::class;
    }

    public function isPassive(): bool
    {
        return $this->type === Passive::class;
    }

    public function isGroupColumn(): bool
    {
        return $this->type === GroupColumn::class;
    }

    public function isSite(): bool
    {
        return $this->type === SiteNodeType::class;
    }

    public function getIsProjected(): bool
    {
        return false;
    }

    public function hasOverriddenTitle(): bool
    {
        $element = $this->getElement();

        return $element && $element->title !== $this->title;
    }

    public function getIsTitleTranslatable(): bool
    {
        return $this->getMenuSettings()->titleTranslationMethod !== Field::TRANSLATION_METHOD_NONE;
    }

    public function getTitleTranslationDescription(): ?string
    {
        return ElementHelper::translationDescription($this->getMenuSettings()->titleTranslationMethod);
    }

    public function getTitleTranslationKey(): string
    {
        $menu = $this->getMenuSettings();

        if ($menu->titleTranslationMethod === Field::TRANSLATION_METHOD_CUSTOM && $menu->titleTranslationKeyFormat !== null) {
            return NodeOutputSafety::renderTranslationKeyTemplate($menu->titleTranslationKeyFormat, $this);
        }

        return ElementHelper::translationKey(
            $this,
            $menu->titleTranslationMethod,
            $menu->titleTranslationKeyFormat,
        );
    }

    public function getSupportedSites(): array
    {
        $nav = $this->getMenuSettings();

        /* @var Site[] $allSites */
        $allSites = ArrayHelper::index($nav->getSites(), 'id');
        $siteIds = [];

        foreach ($nav->getSiteSettings() as $siteSettings) {
            if ($siteSettings->enabled) {
                switch ($nav->propagationMethod) {
                    case MenuSettings::PROPAGATION_METHOD_NONE:
                        $include = $siteSettings->siteId == $this->siteId;

                        break;
                    case MenuSettings::PROPAGATION_METHOD_SITE_GROUP:
                        $include = $allSites[$siteSettings->siteId]->groupId == $allSites[$this->siteId]->groupId;

                        break;
                    case MenuSettings::PROPAGATION_METHOD_LANGUAGE:
                        $include = $allSites[$siteSettings->siteId]->language == $allSites[$this->siteId]->language;

                        break;
                    default:
                        $include = true;

                        break;
                }

                if ($include) {
                    $siteIds[] = $siteSettings->siteId;
                }
            }
        }

        return $siteIds;
    }

    public function getEnabledForPropagatedSitesPreference(?MenuSettings $menu = null): bool
    {
        $menu ??= $this->getMenuSettings();
        $data = is_array($this->data) ? $this->data : [];

        if (array_key_exists(self::ENABLED_FOR_PROPAGATED_SITES_DATA_KEY, $data)) {
            return (bool)$data[self::ENABLED_FOR_PROPAGATED_SITES_DATA_KEY];
        }

        return (bool)($menu->defaultEnabledForPropagatedSites ?? true);
    }

    public function setEnabledForPropagatedSitesPreference(bool $value): void
    {
        $data = is_array($this->data) ? $this->data : [];
        $data[self::ENABLED_FOR_PROPAGATED_SITES_DATA_KEY] = $value;
        $this->data = $data;
    }

    public function applyPropagationEnabledSiteStatuses(bool $enabledOnPropagatedSites, ?bool $enabledOnOwnerSite = null): void
    {
        $menu = $this->getMenuSettings();

        if (!$menu->getHasMultiSiteNodes()) {
            return;
        }

        $ownerSiteId = (int)$this->siteId;
        $enabledOnOwnerSite ??= $this->getEnabledForSite($ownerSiteId) ?? (bool)$this->enabled;
        $map = [];

        foreach ($this->getSupportedSites() as $site) {
            $siteId = is_array($site) ? (int)$site['siteId'] : (int)$site;
            $map[$siteId] = ($siteId === $ownerSiteId) ? $enabledOnOwnerSite : $enabledOnPropagatedSites;
        }

        if ($map === []) {
            return;
        }

        $this->enabled = true;
        $this->setEnabledForSite($map);
    }

    public function publishPendingAdd(): void
    {
        $menu = $this->getMenuSettings();

        if ($menu->getHasMultiSiteNodes()) {
            $this->applyPropagationEnabledSiteStatuses(
                $this->getEnabledForPropagatedSitesPreference($menu),
                true,
            );
        } else {
            $this->enabled = true;
            $this->setEnabledForSite(true);
        }

        $this->_applyLinkedElementStatuses();
        $this->clearPendingPublish();
    }

    public function getGqlTypeName(): string
    {
        return static::gqlTypeNameByContext($this->getMenuSettings());
    }

    public function beforeSave(bool $isNew): bool
    {
        if (
            !$isNew
            && !$this->propagating
            && $this->getIsPendingDelete()
            && Navigation::$plugin->getBuildSessions()->isStagingEnabled()
            && !Navigation::$plugin->getNodes()->isSyncingLinkedNode($this)
        ) {
            $existing = Craft::$app->getElements()->getElementById($this->id, self::class, $this->siteId);

            if ($existing instanceof self && $existing->getIsPendingDelete()) {
                return false;
            }
        }

        /* @var Settings $settings */
        $settings = Navigation::$plugin->getSettings();

        $nav = $this->getMenuSettings();

        // Verify that the menu supports this site
        $navSiteSettings = $nav->getSiteSettings();

        $navSiteSetting = $navSiteSettings[$this->siteId] ?? null;

        if (!$navSiteSetting || !($navSiteSetting->enabled ?? false)) {
            throw new UnsupportedSiteException($this, $this->siteId, "The menu '$nav->name' is not enabled for the site '$this->siteId'");
        }

        // Set the structure ID for Element::attributes() and afterSave()
        $this->structureId = $nav->structureId;

        if (!$this->duplicateOf && $this->hasNewParent()) {
            if ($parentId = $this->getParentId()) {
                $parentNode = Navigation::$plugin->getNodes()->getNodeById($parentId, '*', [
                    'preferSites' => [$this->siteId],
                    'drafts' => null,
                    'draftOf' => false,
                ]);

                if (!$parentNode) {
                    throw new InvalidConfigException("Invalid node ID: $parentId");
                }
            } else {
                $parentNode = null;
            }

            $this->setParent($parentNode);
        }

        $resolvedType = NodeTypeHelper::resolveTypeClass($this->type);

        if ($resolvedType) {
            $this->type = $resolvedType;
        }

        // If this is propagating, we want to fetch the information for that site's linked element
        if ($this->propagating && $this->isElement() && $this->elementId) {
            $nodeType = $this->nodeType();
            $elementType = $nodeType instanceof ElementNodeType ? $nodeType::getElementType() : null;
            $localeElement = Craft::$app->getElements()->getElementById($this->elementId, $elementType, $this->siteId);

            if ($localeElement) {
                // Compare against the original linked site before switching to the translated element.
                $hasOverriddenTitle = $this->hasOverriddenTitle();
                $this->setLinkedElementSiteId($localeElement->siteId);

                if (!$hasOverriddenTitle) {
                    $this->title = $localeElement->title;
                }
            }
        }

        // If no title is set (for a custom node type for instance), generate one.
        if (($this->title === null || $this->title === '') && $this->nodeType()) {
            $this->title = $this->nodeType()->getDefaultTitle();
        }

        if (!$this->isElement()) {
            $this->elementId = null;
            $this->setLinkedElementSiteId(null);
        }

        // Node types can reject invalid source settings or veto persistence.
        if ($this->nodeType() && !$this->nodeType()->beforeSaveNode($isNew)) {
            return false;
        }

        if ($isNew && !$this->propagating && $nav->getHasMultiSiteNodes()) {
            $enabledOnPropagated = $this->getEnabledForPropagatedSitesPreference($nav);

            if ($this->getIsPendingPublish()) {
                $this->applyPropagationEnabledSiteStatuses(false, false);
            } else {
                // Preserve imported/explicit disabled state while normalizing per-site status.
                $this->applyPropagationEnabledSiteStatuses(
                    $this->enabled && $enabledOnPropagated,
                    $this->enabled && (bool)$this->getEnabledForSite(),
                );
            }
        }

        // Staged additions, including staged duplicates, are disabled until published, which
        // applies this instead. Live duplicates keep their source node's state.
        if ($isNew && !$this->propagating && !$this->duplicateOf && !$this->getIsPendingPublish()) {
            $this->_applyLinkedElementStatuses();
        }

        return parent::beforeSave($isNew);
    }

    public function afterSave(bool $isNew): void
    {
        if (!$this->propagating) {
            $nav = $this->getMenuSettings();

            // Get the node record
            if (!$isNew) {
                $record = NodeRecord::findOne($this->id);

                if (!$record) {
                    throw new InvalidConfigException("Invalid node ID: $this->id");
                }
            } else {
                $record = new NodeRecord();
                $record->id = (int)$this->id;
            }

            $wasPendingPublish = $this->getIsPendingPublish();

            // Manual publish (slide-out, Enable, or Save menu) clears the deferred-builder flag.
            // Never clear on the creating save — add-nodes may still be writing `_pendingPublish`.
            if (!$isNew && $this->enabled && $this->getEnabledForSite()) {
                $this->clearPendingPublish();
            }

            $record->elementId = $this->elementId;
            $record->menuId = (int)$this->menuId;
            $record->url = null;
            $record->type = $this->type;
            $record->classes = $this->classes;
            $record->urlSuffix = null;
            $record->customAttributes = $this->customAttributes;
            $record->data = $this->data;
            $record->newWindow = $this->newWindow;

            // Capture the dirty attributes from the record
            $dirtyAttributes = array_keys($record->getDirtyAttributes());

            if (!$record->save(false)) {
                throw new UserException(Craft::t('navigation', 'Couldn’t save node.'));
            }

            if (!$isNew && $wasPendingPublish && !$this->getIsPendingPublish()) {
                Navigation::$plugin->getBuildSessions()->releasePublishedAddition($this);
            }

            Navigation::$plugin->getNodeSites()->saveFromNode($this);

            if ($this->getIsCanonical() && !$this->getIsUnpublishedDraft()) {
                if ($this->hasNewParent()) {
                    $this->_placeInStructure($isNew, $nav);
                }
            }

            $this->setDirtyAttributes($dirtyAttributes);
        } elseif (!Navigation::$plugin->getNodeSites()->getSettings($this->id, $this->siteId)) {
            // Initialize new locales without replacing existing link overrides or clears.
            Navigation::$plugin->getNodeSites()->saveFromNode($this);
        }

        parent::afterSave($isNew);
    }

    public function beforeDelete(): bool
    {
        if (!parent::beforeDelete()) {
            return false;
        }

        // Promoting children can fill a level, so `afterDelete()` compares against the tree as it was.
        // Whole-menu removal intentionally discards the entire constrained tree.
        $this->_limitTreeBeforeDelete = null;

        if (!$this->deletedWithMenu && $this->getIsCanonical()) {
            $menu = Navigation::$plugin->getMenus()->getMenuById($this->menuId);

            if ($menu) {
                $this->_limitTreeBeforeDelete = StructureLimits::snapshot($menu, (int)$this->siteId);
            }
        }

        // Update the node record
        $data = [
            'deletedWithMenu' => $this->deletedWithMenu,
            'parentId' => null,
        ];

        if ($this->structureId) {
            // Remember the parent ID, in case the node needs to be restored later
            $parentId = $this->getAncestors(1)
                ->status(null)
                ->select(['elements.id'])
                ->scalar();

            if ($parentId) {
                $data['parentId'] = $parentId;
            }
        }

        Db::update('{{%navigation_nodes}}', $data, [
            'id' => $this->id,
        ], [], false);

        return true;
    }

    public function afterDelete(): void
    {
        parent::afterDelete();

        // Craft has promoted children but has not committed the deletion yet.
        if ($this->_limitTreeBeforeDelete !== null) {
            $menu = Navigation::$plugin->getMenus()->getMenuById($this->menuId);

            if ($menu) {
                StructureLimits::requireCurrent($menu, (int)$this->siteId, $this->_limitTreeBeforeDelete);
            }

            $this->_limitTreeBeforeDelete = null;
        }
    }

    public function afterRestore(): void
    {
        // Menu-level soft-delete marker must clear so the node is a normal live row again.
        if ($this->deletedWithMenu) {
            $this->deletedWithMenu = false;
            Db::update('{{%navigation_nodes}}', [
                'deletedWithMenu' => false,
            ], [
                'id' => $this->id,
            ], [], false);
        }

        $this->_restoreStructure([]);

        parent::afterRestore();
    }

    public function afterMoveInStructure(int $structureId): void
    {
        // Was the node moved within its group's structure?
        $nav = $this->getMenuSettings();

        if ($nav->structureId == $structureId) {
            // Nodes have no URIs, so only queue a slug and URI update if that ever changes
            if (static::hasUris()) {
                Craft::$app->getElements()->updateElementSlugAndUri($this, true, true, true);
            }

            // If this is the canonical node, update its drafts
            if ($this->getIsCanonical()) {
                /* @var self[] $drafts */
                $drafts = self::find()
                    ->draftOf($this)
                    ->status(null)
                    ->site('*')
                    ->unique()
                    ->all();

                $structuresService = Craft::$app->getStructures();
                $lastElement = $this;

                foreach ($drafts as $draft) {
                    $structuresService->moveAfter($nav->structureId, $draft, $lastElement);
                    $lastElement = $draft;
                }
            }
        }

        parent::afterMoveInStructure($structureId);
    }

    public function getFieldLayout(): ?FieldLayout
    {
        if ($this->trashed) {
            // Deleted menus leave their original layout available for trash and cleanup.
            return $this->fieldLayoutId ? Craft::$app->getFields()->getLayoutById($this->fieldLayoutId, true) : null;
        }

        $nav = $this->menuId === null ? null : $this->getMenuSettings();

        return $nav ? $nav->getFieldLayout() : null;
    }

    public function getCustomAttributesObject(): array
    {
        $object = [];

        foreach ($this->customAttributes as $attribute) {
            // Skip rows without an `attribute` key. Menus migrated from Free Nav before its
            // rows were mapped store `{key, value}`, which would otherwise throw here.
            if (!is_array($attribute) || !array_key_exists('attribute', $attribute)) {
                continue;
            }

            $attribute['value'] ??= null;

            // Normalize some attributes
            if ($attribute['attribute'] === 'class' && !is_array($attribute['value'])) {
                $attribute['value'] = [$attribute['value']];
            }

            $object[$attribute['attribute']] = $attribute['value'];
        }

        return array_filter($object, static fn(mixed $value): bool => $value !== null && $value !== '' && $value !== false && $value !== []);
    }

    public function getLinkedElementId(): ?int
    {
        return $this->elementId;
    }

    public function setLinkedElementId($value): void
    {
        $previousElementId = $this->elementId;

        // This is a required proxy variable when editing a node, due to a conflicting `elementId`.
        if (is_array($value)) {
            $this->elementId = $value[0] ?? null;
        } else {
            $this->elementId = (int)$value;
        }

        // Also check for `0` (string or int) and set correct value for type
        if (!$this->elementId) {
            $this->elementId = null;
        }

        if ($this->elementId !== $previousElementId) {
            $this->_element = null;
            $this->_elementResolved = false;
        }
    }

    public function setLinkedElementSiteId($value): void
    {
        if ($value) {
            $this->elementSiteId = (int)$value;
        }
    }


    // Protected Methods
    // =========================================================================

    protected function getMenuSettings(): MenuSettings
    {
        if ($this->menuId === null) {
            throw new InvalidConfigException('Node is missing its menu ID');
        }

        $nav = Navigation::$plugin->getMenus()->getMenuById($this->menuId);

        if (!$nav) {
            throw new InvalidConfigException('Invalid menu ID: ' . $this->menuId);
        }

        return $nav;
    }

    /**
     * @inheritdoc
     */
    protected function crumbs(): array
    {
        if ($this->menuId === null) {
            return [];
        }

        $nav = Navigation::$plugin->getMenus()->getMenuById($this->menuId);

        if (!$nav) {
            return [];
        }

        $params = [];

        if (Craft::$app->getIsMultiSite()) {
            $site = Craft::$app->getSites()->getSiteById($this->siteId);

            if ($site) {
                $params['site'] = $site->handle;
            }
        }

        return [
            [
                'label' => Craft::t('navigation', 'Menus'),
                'url' => UrlHelper::cpUrl('navigation/menus'),
            ],
            [
                'label' => Craft::t('site', $nav->name),
                'url' => UrlHelper::cpUrl('navigation/menus/build/' . $nav->id, $params),
            ],
        ];
    }

    /**
     * @inheritdoc
     */
    protected function cpEditUrl(): ?string
    {
        return ElementHelper::elementEditorUrl($this, false);
    }

    /**
     * Nodes resolve front-end URLs from linked elements or custom paths, not a dedicated
     * node route. Craft’s default preview target would tokenize that URL and mislead the
     * builder slide-out; full-page editing (and entry previews) belong on the CP edit screen.
     *
     * @inheritdoc
     */
    protected function previewTargets(): array
    {
        return [];
    }

    protected function defineRules(): array
    {
        $rules = parent::defineRules();

        // Must be included to allow `setAttributes()` to work, and treat it as safe. This is so the element
        // slide-out can update the type for draft-changes.
        $rules[] = [['linkedElementId', 'linkedElementSiteId', 'url', 'urlSuffix', 'classes', 'newWindow', 'customAttributes', 'type', 'data', 'parentId'], 'safe'];

        $rules[] = [
            'level',
            function($attribute, $params, Validator $validator): void {
                // Limits stop nodes being added. Saving a stored node, draft or revision adds nothing to the menu,
                // so it stays editable when a lowered limit leaves the menu over it. `StructureLimits` checks any
                // move or structure insert the save makes.
                if ($this->id || $this->getIsDraft() || $this->getIsRevision()) {
                    return;
                }

                $nav = $this->getMenuSettings();

                // Check for max nodes
                if ($nav->maxNodes) {
                    if ($nav->isOverMaxNodes($this)) {
                        $validator->addError($this, $attribute, Craft::t('navigation', 'Exceeded maximum allowed nodes ({number}) for this menu.', ['number' => $nav->maxNodes]));
                    }
                }

                // Check for max nodes at level
                if ($nav->maxNodesSettings) {
                    // Populate the level, because it's not in POST data
                    $this->level = $this->getParent() ? ($this->getParent()->level + 1) : 1;

                    if ($nav->isOverMaxLevel($this)) {
                        $validator->addError($this, $attribute, Craft::t('navigation', 'Exceeded maximum allowed nodes for this level.'));
                    }
                }
            },
            'on' => [self::SCENARIO_DEFAULT, self::SCENARIO_LIVE, self::SCENARIO_ESSENTIALS],
        ];

        $rules[] = [
            'elementId',
            function($attribute, $params, Validator $validator): void {
                // Don't check if this is a draft, likely just switched to different node type
                if (!$this->getIsDraft() && $this->isElement() && empty($this->elementId)) {
                    $validator->addError($this, 'linkedElementId', Craft::t('navigation', 'Linked Element ID is required.'));
                }
            },
            'skipOnEmpty' => false,
            'on' => [self::SCENARIO_DEFAULT, self::SCENARIO_LIVE, self::SCENARIO_ESSENTIALS],
        ];

        return $rules;
    }

    protected function attributeHtml(string $attribute): string
    {
        if ($attribute == 'typeLabel') {
            return $this->getTypeLabelHtml();
        } elseif ($attribute == 'actions') {
            $tags = Html::tag('a', null, ['class' => 'settings icon', 'title' => 'Settings']) . Html::tag('a', null, ['class' => 'delete icon', 'title' => 'Delete']);

            return Html::tag('div', $tags);
        }

        return parent::attributeHtml($attribute);
    }

    protected function metaFieldsHtml(bool $static): string
    {
        $nav = $this->getMenuSettings();

        $fields = [];

        // Type
        $fields[] = (function() use ($static) {
            $nodeTypeOptions = [];

            foreach (Navigation::$plugin->getMenus()->getBuilderTabs($this->getMenuSettings()) as $tab) {
                $nodeTypeOptions[] = [
                    'label' => Craft::t('site', $tab['label']),
                    'value' => $tab['type'],
                ];
            }

            $view = Craft::$app->getView();
            $typeInputId = $view->namespaceInputId('type');
            $js = <<<EOD
(() => {
const \$typeInput = $('#$typeInputId');
const getEditor = () => {
    const \$editorContainer = \$typeInput.closest('[data-element-editor]');
    if (\$editorContainer.length) {
        return \$editorContainer.data('elementEditor');
    }
    return \$typeInput.closest('form').data('elementEditor');
};

\$typeInput.on('change', () => {
    const editor = getEditor();
    if (editor) {
        editor.checkForm(true);
    }
});
})();
EOD;

            if (!$static) {
                $view->registerJs($js);
            }

            return Cp::selectFieldHtml([
                'label' => Craft::t('navigation', 'Type'),
                'id' => 'type',
                'name' => 'type',
                'value' => $this->type,
                'options' => $nodeTypeOptions,
                'disabled' => $static,
            ]);
        })();

        if ($nav->maxLevels !== 1) {
            $fields[] = (function() use ($static) {
                if ($parentId = $this->getParentId()) {
                    $parent = Navigation::$plugin->getNodes()->getNodeById($parentId, $this->siteId);
                } else {
                    // If the node already has structure data, use it. Otherwise, use its canonical node
                    /* @var self|null $parent */
                    $parent = self::find()
                        ->siteId($this->siteId)
                        ->ancestorOf($this->lft ? $this : ($this->getIsCanonical() ? $this->id : $this->getCanonical(true)))
                        ->ancestorDist(1)
                        ->drafts(null)
                        ->draftOf(false)
                        ->status(null)
                        ->one();
                }

                $nav = $this->getMenuSettings();

                return Cp::elementSelectFieldHtml([
                    'label' => Craft::t('app', 'Parent'),
                    'id' => 'parentId',
                    'name' => 'parentId',
                    'elementType' => self::class,
                    'selectionLabel' => Craft::t('app', 'Choose'),
                    'sources' => ["menu:$nav->uid"],
                    'criteria' => $this->_parentOptionCriteria($nav),
                    'limit' => 1,
                    'elements' => $parent ? [$parent] : [],
                    'disabled' => $static,
                ]);
            })();
        }

        $fields[] = parent::metaFieldsHtml($static);

        return implode("\n", $fields);
    }


    // Private Methods
    // =========================================================================

    /**
     * A new link starts from its element's status on each site, the state linked status
     * sync would have left had the element been disabled after it was linked. Later
     * status changes then follow the element through that sync as usual.
     */
    private function _applyLinkedElementStatuses(): void
    {
        $nodeType = $this->nodeType();

        if (!$this->elementId || !$this->isElement() || !$nodeType instanceof ElementNodeType) {
            return;
        }

        $elementType = $nodeType::getElementType();
        $ownerElementSiteId = (int)$this->getElementSiteId();
        $supportedSiteIds = array_map(static fn($site) => is_array($site) ? (int)$site['siteId'] : (int)$site, $this->getSupportedSites());
        $isLive = static fn(?ElementInterface $element): bool => !$element || ($element->enabled && $element->getEnabledForSite());

        // Match how linked status sync decides between the per-site and global flag, so it can
        // later enable the node again when the element is enabled.
        if (!Craft::$app->getIsMultiSite() || count($supportedSiteIds) <= 1) {
            $ownerElement = $elementType::find()->id($this->elementId)->siteId($ownerElementSiteId)->status(null)->one();

            if (!$isLive($ownerElement)) {
                $this->enabled = false;
            }

            return;
        }

        // Load every site's version once, rather than one query per menu site.
        $elements = [];

        foreach ($elementType::find()->id($this->elementId)->site('*')->status(null)->all() as $element) {
            $elements[(int)$element->siteId] = $element;
        }

        $ownerElement = $elements[$ownerElementSiteId] ?? null;
        $ownerSiteId = (int)$this->siteId;
        $siteSettings = $this->id ? Navigation::$plugin->getNodeSites()->getAllSettingsForNode($this->id) : [];
        $map = [];

        foreach ($supportedSiteIds as $siteId) {
            $element = $ownerElement;

            if ($siteId !== $ownerSiteId) {
                // Propagated sites link to their own version of the element when it exists (see beforeSave()).
                $linkedSiteId = $siteSettings[$siteId]->linkedElementSiteId ?? null;
                $element = $elements[$linkedSiteId ?? $siteId] ?? $ownerElement;
            }

            $map[$siteId] = (bool)$this->getEnabledForSite($siteId) && $isLive($element);
        }

        $this->setEnabledForSite($map);
    }

    /**
     * Joins two space-separated attribute values, such as classes or rel keywords, without repeats.
     */
    private static function _mergeAttributeTokens(mixed $current, mixed $extra): string
    {
        $tokens = [];

        foreach ([$current, $extra] as $value) {
            foreach (is_array($value) ? $value : [$value] as $part) {
                // Twig capture blocks pass Markup objects, which render as their string.
                if ((is_scalar($part) && !is_bool($part)) || $part instanceof Stringable) {
                    array_push($tokens, ...preg_split('/\s+/', trim((string)$part), -1, PREG_SPLIT_NO_EMPTY));
                }
            }
        }

        return implode(' ', array_unique($tokens));
    }

    private function _hasEagerLoadedMenu(): bool
    {
        return $this->_eagerLoadedMenuResolved && $this->_eagerLoadedMenuFor === [$this->menuId, $this->siteId];
    }

    /**
     * Wires prev/next across stored Nodes and ProjectedNodes.
     *
     * Craft Elements only accept ElementInterface|false for $_nextElement/$_prevElement,
     * so cross-type pointers are stored on ProjectedNode only.
     */
    private function _wireMixedSiblingPointers(array $nodes): void
    {
        $prev = false;

        foreach ($nodes as $node) {
            if ($node instanceof ProjectedNode) {
                $node->setPrev($prev === false ? false : $prev);

                if ($prev instanceof ProjectedNode) {
                    $prev->setNext($node);
                }
            } elseif ($node instanceof self) {
                if ($prev instanceof self) {
                    $prev->setNext($node);
                    $node->setPrev($prev);
                } else {
                    $node->setPrev(false);

                    if ($prev instanceof ProjectedNode) {
                        $prev->setNext($node);
                    }
                }
            }

            $prev = $node;
        }

        if ($prev instanceof ProjectedNode) {
            $prev->setNext(false);
        } elseif ($prev instanceof self) {
            $prev->setNext(false);
        }
    }

    /**
     * Without pretty URLs, Craft's site URL ends in the script name and the path is passed as the
     * `pathParam` query parameter, so removing the site URL leaves `?p=news/my-article` rather than
     * the URI. This returns the URI in the form pretty URLs give, keeping anything after it, such as
     * a URL suffix, as its query string or fragment.
     */
    private function _uriFromPathParam(string $uri): string
    {
        $generalConfig = Craft::$app->getConfig()->getGeneral();
        $pathParam = $generalConfig->pathParam;

        // The same condition `UrlHelper` uses to put the path in a query parameter.
        if ($generalConfig->omitScriptNameInUrls || $generalConfig->usePathInfo || !$pathParam) {
            return $uri;
        }

        $prefix = '?' . $pathParam . '=';

        if (!str_starts_with($uri, $prefix)) {
            return $uri;
        }

        $uri = substr($uri, strlen($prefix));

        // Craft encodes the path value, slashes aside, so it ends at the next `&`, `?` or `#`.
        $length = strcspn($uri, '&?#');
        $path = urldecode(substr($uri, 0, $length));
        $rest = substr($uri, $length);

        if (str_starts_with($rest, '&')) {
            $rest = '?' . substr($rest, 1);
        }

        return $path . $rest;
    }

    private function _getObject(): array
    {
        // Author templates get a bounded context — not a live User element.
        return NodeOutputSafety::authorTemplateObject();
    }

    /**
     * Menu manage grant is the single backstop for element editor / Elements::saveElement
     * paths that never hit NodesController.
     */
    private function _userCanManageMenu(User $user): bool
    {
        if ($this->menuId === null) {
            return false;
        }

        $nav = Navigation::$plugin->getMenus()->getMenuById($this->menuId);

        return MenuAuth::canManageMenuSite($user, $nav, (int)$this->siteId);
    }

    private function _parentOptionCriteria(MenuSettings $nav): array
    {
        $parentOptionCriteria = [
            'siteId' => $this->siteId,
            'menuId' => $nav->id,
            'status' => null,
            'drafts' => null,
            'draftOf' => false,
        ];

        // Prevent the current node, or any of its descendants, from being selected as a parent
        if ($this->id) {
            $excludeIds = self::find()
                ->descendantOf($this)
                ->drafts(null)
                ->draftOf(false)
                ->status(null)
                ->ids();

            $excludeIds[] = $this->getCanonicalId();
            $parentOptionCriteria['id'] = array_merge(['not'], $excludeIds);
        }

        if ($nav->maxLevels) {
            if ($this->id) {
                // Figure out how deep the ancestors go
                $maxDepth = self::find()
                    ->select('level')
                    ->descendantOf($this)
                    ->status(null)
                    ->leaves()
                    ->scalar();
                $depth = 1 + ($maxDepth ?: $this->level) - $this->level;
            } else {
                $depth = 1;
            }

            $parentOptionCriteria['level'] = sprintf('<=%s', $nav->maxLevels - $depth);
        }

        return $parentOptionCriteria;
    }

    private function _restoreStructure(array $ancestors): void
    {
        $structureId = (int)$this->getMenuSettings()->structureId;
        $row = (new Query())
            ->from('{{%structureelements}}')
            ->where(['structureId' => $structureId, 'elementId' => $this->id])
            ->one();

        // A child’s restore callback may already have placed this ancestor.
        if ($row) {
            foreach (['root', 'lft', 'rgt', 'level'] as $attribute) {
                $this->$attribute = (int)$row[$attribute];
            }

            return;
        }

        if (isset($ancestors[$this->id])) {
            throw new UserException(Craft::t('navigation', 'Couldn’t restore a circular node hierarchy.'));
        }

        $ancestors[$this->id] = true;

        $parentId = (new Query())
            ->select('parentId')
            ->from('{{%navigation_nodes}}')
            ->where(['id' => $this->id])
            ->scalar();
        $parent = $parentId ? self::find()
            ->id($parentId)
            ->menuId($this->menuId)
            ->siteId($this->siteId)
            ->status(null)
            ->one() : null;

        // Craft untrashes the whole batch before calling afterRestore. Place live
        // ancestors first without restoring unselected parents or firing callbacks twice.
        if ($parent) {
            $parent->_restoreStructure($ancestors);
        }

        $structures = Craft::$app->getStructures();
        $placed = $parent
            ? $structures->append($structureId, $this, $parent)
            : $structures->appendToRoot($structureId, $this);

        if (!$placed) {
            throw new UserException(Craft::t('navigation', 'Couldn’t restore node within the menu structure limits.'));
        }
    }

    private function _placeInStructure(bool $isNew, MenuSettings $nav): void
    {
        $parentId = $this->getParentId();
        $structuresService = Craft::$app->getStructures();

        // If this is a provisional draft and its new parent matches the canonical node’s, just drop it from the structure
        if ($this->isProvisionalDraft) {
            $canonicalParentId = self::find()
                ->select(['elements.id'])
                ->ancestorOf($this->getCanonicalId())
                ->ancestorDist(1)
                ->status(null)
                ->scalar();

            if ($parentId == $canonicalParentId) {
                $structuresService->remove($this->structureId, $this);

                return;
            }
        }

        $mode = $isNew ? Structures::MODE_INSERT : Structures::MODE_AUTO;

        if (!$parentId) {
            $placed = $nav->defaultPlacement === MenuSettings::DEFAULT_PLACEMENT_BEGINNING
                ? $structuresService->prependToRoot($this->structureId, $this, $mode)
                : $structuresService->appendToRoot($this->structureId, $this, $mode);
        } else {
            $placed = $nav->defaultPlacement === MenuSettings::DEFAULT_PLACEMENT_BEGINNING
                ? $structuresService->prepend($this->structureId, $this, $this->getParent(), $mode)
                : $structuresService->append($this->structureId, $this, $this->getParent(), $mode);
        }

        if (!$placed) {
            throw new UserException(Craft::t('navigation', 'Couldn’t place node within the menu structure limits.'));
        }
    }
}
