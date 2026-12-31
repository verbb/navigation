<?php
namespace verbb\navigation\controllers;

use verbb\navigation\Navigation;
use verbb\navigation\deprecations\DeprecationHelper;
use verbb\navigation\deprecations\MenusControllerDeprecations;
use verbb\navigation\elements\Menu;
use verbb\navigation\elements\Node as NodeElement;
use verbb\navigation\fieldlayoutelements\ClassesField;
use verbb\navigation\fieldlayoutelements\CustomAttributesField;
use verbb\navigation\fieldlayoutelements\NewWindowField;
use verbb\navigation\fieldlayoutelements\UrlSuffixField;
use verbb\navigation\helpers\MenuAuth;
use verbb\navigation\helpers\MenuConfigTransaction;
use verbb\navigation\helpers\MenuContentFieldLayout;
use verbb\navigation\helpers\MenuPermissions;
use verbb\navigation\helpers\Plugin as NavigationPluginHelper;
use verbb\navigation\models\MenuSettings;
use verbb\navigation\models\MenuSiteSettings;
use verbb\navigation\models\Settings;

use Craft;
use craft\base\ElementContainerFieldInterface;
use craft\base\Field;
use craft\helpers\ArrayHelper;
use craft\helpers\Cp;
use craft\helpers\Json;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\web\Controller;

use yii\base\DynamicModel;
use yii\web\BadRequestHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

use RuntimeException;

class MenusController extends Controller
{
    // Traits
    // =========================================================================

    use MenusControllerDeprecations;


    // Public Methods
    // =========================================================================

    public function actionIndex(): Response
    {
        if ($response = $this->_redirectLegacyNavsUrl('navigation/menus')) {
            return $response;
        }

        // Get the current site from the global query param
        $siteHandle = $this->request->getParam('site', Craft::$app->getSites()->getPrimarySite()->handle);
        $site = Craft::$app->getSites()->getSiteByHandle($siteHandle) ?? Craft::$app->getSites()->getPrimarySite();

        $navigations = Navigation::$plugin->getMenus()->getEditableMenusForSite($site);

        // The first-run panel shows only while no menu exists anywhere, not when this person can't see the ones that do.
        $hasMenus = Navigation::$plugin->getMenus()->getAllMenus() !== [];

        if (!$hasMenus) {
            NavigationPluginHelper::registerAsset('src/menus-index.ts');
        }

        return $this->renderTemplate('navigation/menus/index', [
            'navigations' => $navigations,
            'editable' => MenuAuth::canChangeMenuSettings(),
            'hasMenus' => $hasMenus,
        ]);
    }

    public function actionEditMenu(?int $menuId = null, ?int $navId = null, ?MenuSettings $nav = null, array $limitValues = []): Response
    {
        $menuId = DeprecationHelper::resolveMenuIdParam($menuId, $navId, 'navigation.cp.editMenu.navId');

        if ($response = $this->_redirectLegacyNavsUrl($menuId ? "navigation/menus/edit/$menuId" : 'navigation/menus/new')) {
            return $response;
        }

        if ($nav === null) {
            if ($menuId !== null) {
                $nav = Navigation::$plugin->getMenus()->getMenuById($menuId);

                if (!$nav) {
                    throw new NotFoundHttpException('Menu not found');
                }
            } else {
                $nav = new MenuSettings();

                // Populate the field layout
                $tab1 = new FieldLayoutTab(['name' => 'Node']);
                $tab1->setLayout($nav->fieldLayout);

                $tab1->setElements([
                    Craft::createObject([
                        'class' => NewWindowField::class,
                    ]),
                ]);

                $tab2 = new FieldLayoutTab(['name' => 'Advanced']);
                $tab2->setLayout($nav->fieldLayout);

                $tab2->setElements([
                    Craft::createObject([
                        'class' => UrlSuffixField::class,
                    ]),
                    Craft::createObject([
                        'class' => ClassesField::class,
                    ]),
                    Craft::createObject([
                        'class' => CustomAttributesField::class,
                    ]),
                ]);

                $nav->fieldLayout->setTabs([$tab1, $tab2]);
            }
        }

        if ($nav->id) {
            $this->requirePermission('navigation-editMenu:' . $nav->uid);
        } else {
            $this->requirePermission('navigation-createMenus');
        }

        MenuAuth::requireMenuSettingsChanges();

        $site = Cp::requestedSite($nav->id ? $nav->getSites() : null) ?? Craft::$app->getSites()->getPrimarySite();

        return $this->renderTemplate('navigation/menus/_edit', [
            'menuId' => $menuId,
            'nav' => $nav,
            'site' => $site,
            'limitValues' => $limitValues,
        ]);
    }

    public function actionBuildMenu(?int $menuId = null, ?int $navId = null): Response
    {
        /* @var Settings $settings */
        $settings = Navigation::$plugin->getSettings();
        $defaultSite = false;

        $menuId = DeprecationHelper::resolveMenuIdParam($menuId, $navId, 'navigation.cp.buildMenu.navId');

        if ($menuId !== null && ($response = $this->_redirectLegacyNavsUrl("navigation/menus/build/$menuId"))) {
            return $response;
        }

        if ($menuId !== null) {
            $nav = Navigation::$plugin->getMenus()->getMenuById($menuId);

            if (!$nav) {
                throw new NotFoundHttpException('Menu not found');
            }
        } else {
            $nav = new MenuSettings();
        }

        $siteHandle = $this->request->getParam('site');

        // If not requesting a specific site, use the primary one
        if (!$siteHandle) {
            $defaultSite = true;
            $siteHandle = Craft::$app->getSites()->getPrimarySite()->handle;

            // If they don't have access to the default site, pick the first enabled one
            $site = ArrayHelper::firstWhere($nav->getSites(), 'handle', $siteHandle);

            if (!$site) {
                $siteHandle = $nav->getSites()[0]->handle ?? '';
            }
        }

        // Ensure this is an enabled site, otherwise throw an error
        $site = ArrayHelper::firstWhere($nav->getSites(), 'handle', $siteHandle);

        if (!$site) {
            throw new NotFoundHttpException('Menu not enabled for site: ' . $siteHandle);
        }

        MenuAuth::requireManageMenuSite($this, $nav, (int)$site->id);

        if ($settings->builderLiveStructure) {
            Craft::$app->getSession()->authorize('editStructure:' . $nav->structureId);
        }

        NavigationPluginHelper::registerCpBuilderAssets();

        $menuElement = Menu::find()->id($nav->id)->siteId($site->id)->status(null)->one();

        return $this->renderTemplate('navigation/menus/_build', [
            'menuId' => $menuId,
            'nav' => $nav,
            'menu' => $menuElement,
            'site' => $site,
            'defaultSite' => $defaultSite,
            'settings' => $settings,
            'editable' => MenuAuth::canChangeMenuSettings(),
        ]);
    }

    public function actionSaveMenu(): ?Response
    {
        $this->requirePostRequest();

        $menuId = $this->request->getBodyParam('menuId');

        if ($menuId) {
            $nav = Navigation::$plugin->getMenus()->getMenuById($menuId);

            if (!$nav) {
                throw new BadRequestHttpException("Invalid menu ID: $menuId");
            }

            MenuAuth::requireEditMenu($this, $nav);
        } else {
            MenuAuth::requireCreateMenus($this);
            $nav = new MenuSettings();
        }

        MenuAuth::requireMenuSettingsChanges();

        $nav->name = $this->request->getBodyParam('name');
        $nav->handle = $this->request->getBodyParam('handle');
        $nav->instructions = $this->request->getBodyParam('instructions');
        $nav->propagationMethod = $this->request->getBodyParam('propagationMethod', MenuSettings::PROPAGATION_METHOD_ALL);
        $nav->titleTranslationMethod = $this->request->getBodyParam('titleTranslationMethod', Field::TRANSLATION_METHOD_SITE);
        $nav->titleTranslationKeyFormat = $this->request->getBodyParam('titleTranslationKeyFormat') ?: null;
        $nav->defaultEnabledForPropagatedSites = (bool)$this->request->getBodyParam('defaultEnabledForPropagatedSites', true);
        // Validate raw input before assigning typed properties so invalid limits cannot become unlimited.
        $limits = new DynamicModel([
            'maxLevels' => $this->request->getBodyParam('maxLevels'),
            'maxNodes' => $this->request->getBodyParam('maxNodes'),
        ]);
        $limits->setAttributeLabels($nav->attributeLabels());

        foreach ($limits->getAttributes() as $attribute => $value) {
            foreach ($nav->getActiveValidators($attribute) as $validator) {
                $validator->validateAttributes($limits, [$attribute]);
            }

            if (!$limits->hasErrors($attribute)) {
                $nav->$attribute = (int)$value ?: null;
            }
        }

        $nav->maxNodesSettings = $this->request->getBodyParam('maxNodesSettings') ?: [];
        $nav->permissions = MenuPermissions::normalize($this->request->getBodyParam('permissions') ?? []);
        $nav->defaultPlacement = $this->request->getBodyParam('defaultPlacement') ?? $nav->defaultPlacement;
        $nav->showSiteMenu = $this->request->getBodyParam('showSiteMenu');

        $allSiteSettings = [];
        $existingSiteSettings = $nav->getSiteSettings();
        $user = Craft::$app->getUser()->getIdentity();

        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            if (!MenuAuth::canEditSite($user, (int)$site->id)) {
                $siteSettings = $existingSiteSettings[$site->id] ?? new MenuSiteSettings([
                    'siteId' => $site->id,
                    'enabled' => false,
                ]);
                $allSiteSettings[$site->id] = $siteSettings;

                continue;
            }

            $postedSettings = $this->request->getBodyParam('sites.' . $site->handle);

            $siteSettings = new MenuSiteSettings();
            $siteSettings->siteId = $site->id;

            // Enabled by default, particularly for non-multi-sites
            $siteSettings->enabled = $postedSettings['enabled'] ?? true;

            $allSiteSettings[$site->id] = $siteSettings;
        }

        $nav->setSiteSettings($allSiteSettings);

        // Set the nav field layout
        $fieldLayout = Craft::$app->getFields()->assembleLayoutFromPost();
        $fieldLayout->type = NodeElement::class;
        $nav->setFieldLayout($fieldLayout);

        $menuFieldLayout = MenuContentFieldLayout::withoutTitle(
            Craft::$app->getFields()->assembleLayoutFromPost('menuFieldLayout'),
        );
        $menuFieldLayout->type = Menu::class;
        $nav->setMenuFieldLayout($menuFieldLayout);

        if ($limits->hasErrors()) {
            $nav->validate();
            $nav->addErrors($limits->getErrors());
        }

        if ($limits->hasErrors() || !Navigation::$plugin->getMenus()->saveMenu($nav)) {
            $this->setFailFlash(Craft::t('navigation', 'Unable to save menu.'));

            Craft::$app->getUrlManager()->setRouteParams([
                'nav' => $nav,
                'limitValues' => array_map(static fn($value) => is_scalar($value) ? $value : '', $limits->getAttributes()),
            ]);

            return null;
        }

        $this->setSuccessFlash(Craft::t('navigation', 'Menu saved.'));

        return $this->redirectToPostedUrl($nav);
    }

    public function actionReorderMenu(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        MenuAuth::requireMenuSettingsChanges();

        $navIds = Json::decode($this->request->getRequiredBodyParam('ids'));

        if (!is_array($navIds) || $navIds === []) {
            throw new BadRequestHttpException('Invalid menu IDs.');
        }

        $seen = [];

        foreach ($navIds as $navOrder => $menuId) {
            // Craft's AdminTable reads IDs from data attributes, so its JSON payload contains strings.
            if (!is_int($menuId) && !is_string($menuId)) {
                throw new BadRequestHttpException('Invalid menu IDs.');
            }

            $menuId = filter_var($menuId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

            if ($menuId === false || isset($seen[$menuId])) {
                throw new BadRequestHttpException('Invalid menu IDs.');
            }

            $navIds[$navOrder] = $menuId;
            $seen[$menuId] = true;
            $menu = Navigation::$plugin->getMenus()->getMenuById($menuId);
            MenuAuth::requireEditMenu($this, $menu);
        }

        Navigation::$plugin->getMenus()->reorderMenus($navIds);

        return $this->asSuccess();
    }

    public function actionDeleteMenu(): Response
    {
        $this->requirePostRequest();

        $menuId = $this->request->getRequiredBodyParam('id');
        $nav = Navigation::$plugin->getMenus()->getMenuById($menuId);

        MenuAuth::requireDeleteMenu($this, $nav);
        MenuAuth::requireMenuSettingsChanges();

        Navigation::$plugin->getMenus()->deleteMenuById($menuId);

        return $this->asSuccess();
    }

    public function actionDuplicateMenu(): ?Response
    {
        $this->requirePostRequest();

        $menuId = $this->request->getRequiredBodyParam('id');
        $nav = Navigation::$plugin->getMenus()->getMenuById($menuId);

        // Duplicate reads the source menu and creates a new one.
        MenuAuth::requireManageMenu($this, $nav);
        MenuAuth::requireCreateMenus($this);
        MenuAuth::requireMenuSettingsChanges();

        // A menu copy can include propagated content from every enabled site.
        foreach ($nav->getSiteIds() as $siteId) {
            MenuAuth::requireManageMenuSite($this, $nav, (int)$siteId);
        }

        $sources = NodeElement::find()->menuId($nav->id)->site('*')->unique()
            ->status(null)->orderBy(['structureelements.lft' => SORT_ASC])->all();
        MenuAuth::requireDuplicatableNodes($sources);

        foreach ($sources as $source) {
            if ($source->getIsPendingPublish() || $source->getIsPendingDelete()) {
                throw new BadRequestHttpException('Save or discard pending changes before duplicating this menu.');
            }
        }

        return MenuConfigTransaction::run(function() use ($nav, $sources) {
            $newNav = clone $nav;
            $newNav->id = null;
            $newNav->handle .= rand();
            $newNav->structureId = null;
            $newNav->uid = null;
            $newNav->fieldLayoutId = null;
            $newNav->menuFieldLayoutId = null;
            $newNav->setSiteSettings($nav->getSiteSettings());

            // Independent layouts prevent edits/deletion of the copy affecting its source.
            // Rehydrate before resetting UUIDs so nested tabs/elements are not shared objects.
            $nodeLayout = FieldLayout::createFromConfig($nav->getFieldLayout()->getConfig() ?? []);
            $nodeLayout->type = NodeElement::class;
            $nodeLayout->resetUids();
            $newNav->setFieldLayout($nodeLayout);
            $menuLayout = FieldLayout::createFromConfig($nav->getMenuFieldLayout()->getConfig() ?? []);
            $menuLayout->type = Menu::class;
            $menuLayout->resetUids();
            $newNav->setMenuFieldLayout($menuLayout);

            if (!Navigation::$plugin->getMenus()->saveMenu($newNav)) {
                throw new RuntimeException('Unable to duplicate menu.');
            }

            $newNav = Navigation::$plugin->getMenus()->getMenuById($newNav->id);

            // Snapshot the source traversal before writing; copies must never become source children.
            $copies = [];
            $structures = Craft::$app->getStructures();

            foreach ($sources as $source) {
                $copy = Craft::$app->getElements()->duplicateElement($source, ['menuId' => $newNav->id, 'fieldLayoutId' => $newNav->fieldLayoutId, 'parentId' => null, 'parent' => null], false);
                $parent = $copies[$source->getParentId()] ?? null;
                $placed = $parent
                    ? $structures->append($newNav->structureId, $copy, $parent)
                    : $structures->appendToRoot($newNav->structureId, $copy);

                if (!$placed) {
                    throw new RuntimeException('Unable to duplicate menu structure.');
                }

                $copies[$source->id] = $copy;
            }

            // Nested-element fields (Matrix, Content Block, Addresses) can't be copied by value, because the copy would
            // become a second owner of the source's nested elements. Craft duplicates them instead, for all sites at once.
            $nestedContentDuplicated = false;

            foreach ($nav->getSiteIds() as $siteId) {
                $source = Menu::find()->id($nav->id)->siteId($siteId)->status(null)->one();
                $target = Menu::find()->id($newNav->id)->siteId($siteId)->status(null)->one();

                if ($source && $target) {
                    $containerFields = array_filter($target->getFieldLayout()?->getCustomFields() ?? [], fn($field) => $field instanceof ElementContainerFieldInterface);
                    $containerHandles = array_map(fn($field) => $field->handle, $containerFields);
                    $target->setFieldValues(array_diff_key($source->getFieldValues(), array_flip($containerHandles)));

                    if (!Craft::$app->getElements()->saveElement($target)) {
                        throw new RuntimeException('Unable to duplicate menu content.');
                    }

                    if (!$nestedContentDuplicated) {
                        // `saveElement()` ignores `duplicateOf`, so run the fields' propagation hook the way
                        // `Elements::duplicateElement()` does. It also covers the menu's other sites.
                        $target->duplicateOf = $source;

                        foreach ($containerFields as $field) {
                            $field->afterElementPropagate($target, false);
                        }

                        $target->duplicateOf = null;
                        $nestedContentDuplicated = true;
                    }
                }
            }

            return $this->asSuccess();
        });
    }
}
