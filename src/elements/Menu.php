<?php
namespace verbb\navigation\elements;

use verbb\navigation\Navigation;
use verbb\navigation\deprecations\MenuDeprecations;
use verbb\navigation\elements\db\MenuQuery;
use verbb\navigation\helpers\MenuAuth;
use verbb\navigation\models\MenuSettings;

use Craft;
use craft\base\Element;
use craft\elements\User;
use craft\errors\InvalidPluginException;
use craft\models\FieldLayout;

use yii\base\InvalidConfigException;

class Menu extends Element
{
    // Static Methods
    // =========================================================================

    public static function displayName(): string
    {
        // Craft’s own jobs, such as a queued resave, use this in their names, where an error would stop the rest of the queue.
        // Navigation’s translations aren’t available while it’s disabled.
        return Navigation::$plugin ? Craft::t('navigation', 'Menu') : 'Menu';
    }

    public static function pluralDisplayName(): string
    {
        return Navigation::$plugin ? Craft::t('navigation', 'Menus') : 'Menus';
    }

    public static function refHandle(): ?string
    {
        return 'menu';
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
        return false;
    }

    public static function trackChanges(): bool
    {
        return true;
    }

    public static function find(): MenuQuery
    {
        return new MenuQuery(static::class);
    }

    public static function gqlTypeNameByContext(mixed $context): string
    {
        return $context->handle . '_Menu';
    }

    public static function gqlScopesByContext(mixed $context): array
    {
        return ['navigationMenus.' . ($context->menuUid ?? $context->uid)];
    }


    // Traits
    // =========================================================================

    use MenuDeprecations;


    // Properties
    // =========================================================================

    public ?int $structureId = null;
    public ?int $nodeFieldLayoutId = null;
    public ?int $menuFieldLayoutId = null;
    public ?string $handle = null;
    public ?string $instructions = null;
    public ?int $sortOrder = null;
    public string $propagationMethod = MenuSettings::PROPAGATION_METHOD_ALL;
    public ?int $maxNodes = null;
    public array $maxNodesSettings = [];
    public array $permissions = [];
    public string $defaultPlacement = MenuSettings::DEFAULT_PLACEMENT_END;
    public bool $showSiteMenu = true;
    public ?string $menuUid = null;


    // Public Methods
    // =========================================================================

    public function setScenario($value): void
    {
        // Craft’s resave and propagate jobs set this just before they save each of these. While Navigation is disabled they’d otherwise
        // finish without doing their work, so this makes them fail instead, and they can be retried.
        if (!Navigation::$plugin) {
            throw new InvalidPluginException('navigation', 'Menus can’t be saved while Navigation is disabled.');
        }

        parent::setScenario($value);
    }

    public function getMenuHandle(): string
    {
        return (string)$this->handle;
    }

    public function getNodeFieldLayout(): ?FieldLayout
    {
        return $this->getMenuSettings()->getFieldLayout();
    }

    public function getFieldLayout(): ?FieldLayout
    {
        if (!$this->menuFieldLayoutId) {
            return null;
        }

        return Craft::$app->getFields()->getLayoutById($this->menuFieldLayoutId);
    }

    public function getGqlTypeName(): string
    {
        return static::gqlTypeNameByContext($this);
    }

    public function afterSave(bool $isNew): void
    {
        if ($this->handle) {
            Navigation::$plugin->getNavigationCache()->invalidateByHandle($this->handle);
        }

        parent::afterSave($isNew);
    }

    public function canView(User $user): bool
    {
        $menu = Navigation::$plugin->getMenus()->getMenuById($this->id);
        return MenuAuth::canManageMenuSite($user, $menu, (int)$this->siteId);
    }

    public function canSave(User $user): bool
    {
        return $this->canView($user);
    }

    public function canDelete(User $user): bool
    {
        // Canonical menus must be removed through their project-config lifecycle.
        return $this->getIsDraft() && $this->canView($user);
    }


    // Protected Methods
    // =========================================================================

    protected function getMenuSettings(): MenuSettings
    {
        $nav = Navigation::$plugin->getMenus()->getMenuById($this->id);

        if (!$nav) {
            throw new InvalidConfigException('Invalid menu ID: ' . $this->id);
        }

        return $nav;
    }
}
