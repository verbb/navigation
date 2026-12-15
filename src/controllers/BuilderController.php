<?php
namespace verbb\navigation\controllers;

use verbb\navigation\Navigation;
use verbb\navigation\elements\Menu;
use verbb\navigation\elements\Node;
use verbb\navigation\helpers\BuilderStructureRevision;
use verbb\navigation\helpers\MenuAuth;
use verbb\navigation\helpers\MenuContentFieldLayout;

use Craft;
use craft\elements\actions\Duplicate;
use craft\elements\actions\SetStatus;
use craft\helpers\ArrayHelper;
use craft\helpers\Html;
use craft\web\Controller;
use craft\web\Response as CraftResponse;

use yii\web\BadRequestHttpException;
use yii\web\ConflictHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

use Throwable;

class BuilderController extends Controller
{
    // Public Methods
    // =========================================================================

    public function actionStageDelete(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        [, , $menu] = $this->_requireBuilderMenuContext();

        return BuilderStructureRevision::trackMutation($menu, fn() => $this->_stageDelete());
    }

    public function actionDuplicateNodes(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        [, , $menu] = $this->_requireBuilderMenuContext();

        $duplicate = fn() => BuilderStructureRevision::trackMutation($menu, fn() => $this->_duplicateNodes());
        $revision = $this->request->getBodyParam('structureRevision');

        // A lost response must not let the same stale builder create another copy.
        // Older integrations without a revision retain their existing behavior.
        if ($revision !== null) {
            try {
                return BuilderStructureRevision::apply($menu, $revision, $duplicate);
            } catch (ConflictHttpException $e) {
                throw new ConflictHttpException(Craft::t('navigation', 'This menu changed since it was loaded. Reload it to review the current nodes before duplicating again.'));
            }
        }

        return $duplicate();
    }

    public function actionGetState(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $menuId = (int)$this->request->getRequiredBodyParam('menuId');
        $siteId = (int)$this->request->getRequiredBodyParam('siteId');

        $nav = Navigation::$plugin->getMenus()->getMenuById($menuId);

        if (!$nav) {
            throw new BadRequestHttpException("Invalid menu ID: $menuId");
        }

        MenuAuth::requireManageMenuSite($this, $nav, $siteId);

        return $this->asSuccess(data: Navigation::$plugin->getBuilderState()->getState($menuId, $siteId));
    }

    public function actionSaveDraft(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $buildSessions = Navigation::$plugin->getBuildSessions();

        if (!$buildSessions->isStagingEnabled()) {
            throw new BadRequestHttpException('Builder staging is disabled.');
        }

        $menuId = (int)$this->request->getRequiredBodyParam('menuId');
        $siteId = (int)$this->request->getRequiredBodyParam('siteId');

        $nav = Navigation::$plugin->getMenus()->getMenuById($menuId);

        if (!$nav) {
            throw new BadRequestHttpException("Invalid menu ID: $menuId");
        }

        MenuAuth::requireManageMenuSite($this, $nav, $siteId);

        $structureMoves = $this->request->getBodyParam('structureMoves');
        $menuContentDraft = $this->request->getBodyParam('menuContentDraft');

        if ($structureMoves !== null && !is_array($structureMoves)) {
            throw new BadRequestHttpException('Invalid structure moves payload.');
        }

        if ($menuContentDraft !== null && !is_array($menuContentDraft)) {
            throw new BadRequestHttpException('Invalid menu content draft payload.');
        }

        $session = $buildSessions->getOrCreate($menuId, $siteId);
        $revision = $this->request->getBodyParam('structureRevision');
        $buildSessions->saveDraft($session, $structureMoves, $menuContentDraft, is_string($revision) ? $revision : null);

        $session = $buildSessions->getSession($menuId, $siteId);

        return $this->asSuccess(Craft::t('navigation', 'Draft saved.'), [
            'session' => $session ? $buildSessions->sessionToArray($session) : null,
        ]);
    }

    /**
     * Persist structure moves immediately when Live Structure Saves is enabled.
     * Staging mode keeps moves client-side until Save menu.
     */
    public function actionApplyStructure(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $buildSessions = Navigation::$plugin->getBuildSessions();

        if ($buildSessions->isStagingEnabled()) {
            throw new BadRequestHttpException('Builder staging is enabled; save the menu to apply structure changes.');
        }

        $menuId = (int)$this->request->getRequiredBodyParam('menuId');
        $siteId = (int)$this->request->getRequiredBodyParam('siteId');
        $moves = $this->request->getBodyParam('moves', []);

        if (!is_array($moves) || $moves === []) {
            throw new BadRequestHttpException('Invalid moves payload.');
        }

        $nav = Navigation::$plugin->getMenus()->getMenuById($menuId);

        if (!$nav) {
            throw new BadRequestHttpException("Invalid menu ID: $menuId");
        }

        MenuAuth::requireManageMenuSite($this, $nav, $siteId);

        // Match the build-page authorize so Craft’s structure service accepts moves.
        Craft::$app->getSession()->authorize('editStructure:' . $nav->structureId);

        $cache = Navigation::$plugin->getNavigationCache();

        try {
            $structureRevision = $cache->batchInvalidations(function() use ($nav, $siteId, $moves, $buildSessions, $cache) {
                $revision = Craft::$app->getDb()->transaction(function() use ($nav, $siteId, $moves, $buildSessions) {
                    BuilderStructureRevision::requireCurrent($nav, $this->request->getBodyParam('structureRevision'));
                    MenuAuth::requireStructureMoves($nav, $siteId, $moves);
                    $buildSessions->applyStructureMoves($nav, $siteId, $moves);

                    return BuilderStructureRevision::get($nav);
                });

                $cache->invalidateMenuSite($nav->uid, $siteId);

                return $revision;
            });
        } catch (ConflictHttpException $e) {
            throw $e;
        } catch (BadRequestHttpException $e) {
            return $this->asFailure($e->getMessage());
        } catch (Throwable $e) {
            Craft::error('Failed to apply live structure: ' . $e->getMessage(), __METHOD__);

            return $this->asFailure(Craft::t('navigation', 'Couldn’t save menu structure.'));
        }

        return $this->asSuccess(Craft::t('navigation', 'Menu structure saved.'), [
            'structureRevision' => $structureRevision,
        ]);
    }


    public function actionMenuContentSlideout(): Response
    {
        $this->requireCpRequest();

        $menuId = (int)$this->request->getParam('menuId');
        $siteId = (int)$this->request->getParam('siteId');

        [$menuElement, $fieldLayout] = $this->_getMenuContentContext($menuId, $siteId);

        return $this->asCpScreen()
            ->docTitle(Craft::t('navigation', 'Menu content'))
            ->title(Craft::t('navigation', 'Menu content'))
            ->action('navigation/builder/menu-content-slideout-save')
            ->submitButtonLabel(Craft::t('app', 'Save'))
            ->prepareScreen(function(CraftResponse $response) use ($menuElement, $fieldLayout, $menuId, $siteId) {
                $formContent = $fieldLayout->createForm($menuElement, false, [
                    'registerDeltas' => true,
                ]);

                $components = [
                    Html::hiddenInput('menuId', (string)$menuId),
                    Html::hiddenInput('siteId', (string)$siteId),
                    Html::hiddenInput('fieldsLocation', 'fields'),
                    $formContent->render(),
                ];

                $response
                    ->tabs($formContent->getTabMenu())
                    ->contentHtml(implode("\n", $components));
            });
    }

    public function actionMenuContentSlideoutSave(): Response
    {
        $this->requirePostRequest();

        $menuId = (int)$this->request->getRequiredBodyParam('menuId');
        $siteId = (int)$this->request->getRequiredBodyParam('siteId');

        $nav = Navigation::$plugin->getMenus()->getMenuById($menuId);

        if (!$nav) {
            throw new BadRequestHttpException("Invalid menu ID: $menuId");
        }

        MenuAuth::requireManageMenuSite($this, $nav, $siteId);

        if (!Navigation::$plugin->getMenus()->saveMenuContentFromRequest($menuId, $siteId)) {
            return $this->asFailure(Craft::t('navigation', 'Couldn’t save menu content.'), [
                'errors' => Navigation::$plugin->getMenus()->getMenuContentSaveErrors(),
            ]);
        }

        $buildSessions = Navigation::$plugin->getBuildSessions();
        $session = $buildSessions->getSession($menuId, $siteId);

        if ($session && $session->menuContentDraft !== []) {
            $buildSessions->clearMenuContentDraft($session);
        }

        return $this->asSuccess(Craft::t('navigation', 'Menu content saved.'));
    }

    public function actionMenuContentForm(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $menuId = (int)$this->request->getRequiredBodyParam('menuId');
        $siteId = (int)$this->request->getRequiredBodyParam('siteId');

        $nav = Navigation::$plugin->getMenus()->getMenuById($menuId);

        if (!$nav) {
            throw new BadRequestHttpException("Invalid menu ID: $menuId");
        }

        MenuAuth::requireManageMenuSite($this, $nav, $siteId);

        $site = Craft::$app->getSites()->getSiteById($siteId);

        if (!$site || !ArrayHelper::firstWhere($nav->getSites(), 'id', $siteId)) {
            throw new BadRequestHttpException("Invalid site ID: $siteId");
        }

        $menuContentTabs = Navigation::$plugin->getMenus()->getMenuContentTabsForBuilder($menuId, $siteId);

        return $this->asSuccess(data: [
            'tabs' => array_map(static fn(array $tab) => [
                'id' => $tab['id'],
                'label' => $tab['label'],
                'html' => $tab['html'],
            ], $menuContentTabs),
        ]);
    }

    public function actionSaveMenuContent(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $menuId = (int)$this->request->getRequiredBodyParam('menuId');
        $siteId = (int)$this->request->getRequiredBodyParam('siteId');

        $nav = Navigation::$plugin->getMenus()->getMenuById($menuId);

        if (!$nav) {
            throw new BadRequestHttpException("Invalid menu ID: $menuId");
        }

        MenuAuth::requireManageMenuSite($this, $nav, $siteId);

        if (!Navigation::$plugin->getMenus()->saveMenuContentFromRequest($menuId, $siteId)) {
            return $this->asFailure(Craft::t('navigation', 'Couldn’t save menu content.'), [
                'errors' => Navigation::$plugin->getMenus()->getMenuContentSaveErrors(),
            ]);
        }

        $buildSessions = Navigation::$plugin->getBuildSessions();
        $session = $buildSessions->getSession($menuId, $siteId);

        if ($session && $session->menuContentDraft !== []) {
            $buildSessions->clearMenuContentDraft($session);
        }

        return $this->asSuccess(Craft::t('navigation', 'Menu content saved.'));
    }

    public function actionSetNodeStatus(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        [$menuId, $siteId, $nav] = $this->_requireBuilderMenuContext();
        $nodeIds = $this->_normalizeNodeIds($this->request->getBodyParam('nodeIds', []));
        $status = (string)$this->request->getRequiredBodyParam('status');

        if (!in_array($status, ['enabled', 'disabled'], true)) {
            throw new BadRequestHttpException('Invalid status.');
        }

        if ($nodeIds === []) {
            throw new BadRequestHttpException('No nodes selected.');
        }

        $action = Craft::createObject([
            'class' => SetStatus::class,
            'status' => $status,
        ]);
        $action->setElementType(Node::class);

        $query = Node::find()
            ->id($nodeIds)
            ->menuId($menuId)
            ->siteId($siteId)
            ->status(null);

        // Craft's bulk action silently skips unauthorized elements. Reject the
        // whole request here so pending work is neither published nor reported saved.
        foreach ($query->all() as $node) {
            if (!Craft::$app->getElements()->canSave($node)) {
                throw new ForbiddenHttpException('User is not authorized to update this node.');
            }
        }

        if (!$action->performAction($query)) {
            return $this->asFailure($action->getMessage() ?? Craft::t('app', 'Could not update status due to a validation error.'));
        }

        return $this->_builderNodesSuccess(
            $menuId,
            $siteId,
            $action->getMessage() ?? Craft::t('app', 'Status updated.'),
        );
    }



    // Private Methods
    // =========================================================================

    private function _stageDelete(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $buildSessions = Navigation::$plugin->getBuildSessions();
        $menuId = (int)$this->request->getRequiredBodyParam('menuId');
        $siteId = (int)$this->request->getRequiredBodyParam('siteId');
        $nodeId = (int)$this->request->getRequiredBodyParam('nodeId');
        $withDescendants = (bool)$this->request->getBodyParam('withDescendants', false);

        $nav = Navigation::$plugin->getMenus()->getMenuById($menuId);

        if (!$nav) {
            throw new BadRequestHttpException("Invalid menu ID: $menuId");
        }

        MenuAuth::requireManageMenuSite($this, $nav, $siteId);

        $node = Node::find()
            ->id($nodeId)
            ->siteId($siteId)
            ->menuId($menuId)
            ->status(null)
            ->one();

        if (!$node || $node->getIsPendingDelete()) {
            return $this->asFailure(Craft::t('navigation', 'Couldn’t stage node for deletion.'));
        }

        // Live Structure Saves: no build session — hard-delete immediately.
        if (!$buildSessions->isStagingEnabled()) {
            $elementsService = Craft::$app->getElements();
            $toDelete = [$node];

            if ($withDescendants) {
                $descendants = Node::find()
                    ->descendantOf($node)
                    ->siteId($siteId)
                    ->menuId($menuId)
                    ->status(null)
                    ->orderBy(['structureelements.lft' => SORT_DESC])
                    ->all();

                $toDelete = array_merge($descendants, $toDelete);
            }

            $transaction = Craft::$app->getDb()->beginTransaction();

            try {
                foreach ($toDelete as $deleteNode) {
                    if (!$elementsService->deleteElement($deleteNode, true)) {
                        throw new BadRequestHttpException(Craft::t('navigation', 'Couldn’t delete node.'));
                    }
                }

                $transaction->commit();
            } catch (Throwable $e) {
                $transaction->rollBack();
                Craft::error('Failed to delete node in live structure mode: ' . $e->getMessage(), __METHOD__);

                return $this->asFailure(Craft::t('navigation', 'Couldn’t delete node.'));
            }

            Navigation::$plugin->getNavigationCache()->invalidateMenuSite($nav->uid, $siteId);

            return $this->asSuccess(Craft::t('navigation', 'Node deleted.'), [
                'structureRevision' => BuilderStructureRevision::get($nav),
                'session' => null,
                'nodes' => Navigation::$plugin->getBuilderState()->nodesToArray($this->_builderNodes($menuId, $siteId)),
            ]);
        }

        $session = $buildSessions->getOrCreate($menuId, $siteId);

        try {
            $buildSessions->stageDelete($session, $node, $withDescendants);
        } catch (Throwable $e) {
            Craft::error('Failed to stage node deletion: ' . $e->getMessage(), __METHOD__);

            return $this->asFailure(Craft::t('navigation', 'Couldn’t stage node for deletion.'));
        }

        $session = $buildSessions->getSession($menuId, $siteId);

        return $this->asSuccess(Craft::t('navigation', 'Node staged for deletion. Save menu to apply.'), [
            'structureRevision' => BuilderStructureRevision::get($nav),
            'session' => $session ? $buildSessions->sessionToArray($session) : null,
            'nodes' => Navigation::$plugin->getBuilderState()->nodesToArray($this->_builderNodes($menuId, $siteId)),
        ]);
    }

    private function _duplicateNodes(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        [$menuId, $siteId, $nav] = $this->_requireBuilderMenuContext();
        $nodeIds = $this->_normalizeNodeIds($this->request->getBodyParam('nodeIds', []));
        $deep = (bool)$this->request->getBodyParam('deep', false);

        if ($nodeIds === []) {
            throw new BadRequestHttpException('No nodes selected.');
        }

        if ($deep && (int)$nav->maxLevels === 1) {
            throw new BadRequestHttpException('This menu does not support nested nodes.');
        }

        MenuAuth::requireDuplicatableNodes(
            Node::find()->id($nodeIds)->menuId($menuId)->siteId($siteId)->status(null)->all(),
            $deep,
        );

        $buildSessions = Navigation::$plugin->getBuildSessions();
        $deferPublish = $buildSessions->isStagingEnabled();

        if ($deferPublish) {
            $result = Navigation::$plugin->getNodes()->duplicateNodesForBuilder(
                $menuId,
                $siteId,
                $nodeIds,
                $deep,
                true,
            );

            if ($result['successCount'] === 0) {
                return $this->asFailure(Craft::t('app', 'Could not duplicate elements due to validation errors.'));
            }

            if ($result['duplicatedNodeIds'] !== []) {
                $session = $buildSessions->getOrCreate($menuId, $siteId);
                $buildSessions->stageAddedNodes($session, $result['duplicatedNodeIds']);
            }

            if ($result['failCount'] !== 0) {
                $message = Craft::t('app', 'Could not duplicate all elements due to validation errors.');
            } else {
                $message = Craft::t('navigation', 'Node{plural} duplicated. Save menu to apply.', [
                    'plural' => $result['successCount'] > 1 ? 's' : '',
                ]);
            }

            return $this->_builderNodesSuccess($menuId, $siteId, $message, [
                'duplicatedNodeIds' => $result['duplicatedNodeIds'],
                'duplications' => $result['duplications'],
            ]);
        }

        $action = Craft::createObject([
            'class' => Duplicate::class,
            'deep' => $deep,
        ]);
        $action->setElementType(Node::class);

        $query = Node::find()
            ->id($nodeIds)
            ->menuId($menuId)
            ->siteId($siteId)
            ->status(null);

        if ($deep) {
            $query->orderBy(['structureelements.lft' => SORT_ASC]);
        }

        if (!$action->performAction($query)) {
            return $this->asFailure($action->getMessage() ?? Craft::t('app', 'Could not duplicate elements due to validation errors.'));
        }

        return $this->_builderNodesSuccess(
            $menuId,
            $siteId,
            $action->getMessage() ?? Craft::t('app', 'Elements duplicated.'),
        );
    }

    private function _requireBuilderMenuContext(): array
    {
        $menuId = (int)$this->request->getRequiredBodyParam('menuId');
        $siteId = (int)$this->request->getRequiredBodyParam('siteId');

        $nav = Navigation::$plugin->getMenus()->getMenuById($menuId);

        if (!$nav) {
            throw new BadRequestHttpException("Invalid menu ID: $menuId");
        }

        MenuAuth::requireManageMenuSite($this, $nav, $siteId);

        return [$menuId, $siteId, $nav];
    }

    private function _normalizeNodeIds(mixed $nodeIds): array
    {
        if (!is_array($nodeIds)) {
            throw new BadRequestHttpException('Invalid node IDs payload.');
        }

        return array_values(array_unique(array_map('intval', $nodeIds)));
    }

    private function _builderNodesSuccess(int $menuId, int $siteId, string $message, array $extra = []): Response
    {
        $buildSessions = Navigation::$plugin->getBuildSessions();
        $session = $buildSessions->getSession($menuId, $siteId);

        return $this->asSuccess($message, array_merge([
            'structureRevision' => BuilderStructureRevision::get(Navigation::$plugin->getMenus()->getMenuById($menuId)),
            'session' => $session ? $buildSessions->sessionToArray($session) : null,
            'nodes' => Navigation::$plugin->getBuilderState()->nodesToArray($this->_builderNodes($menuId, $siteId)),
        ], $extra));
    }

    private function _builderNodes(int $menuId, int $siteId): array
    {
        $nodes = Node::find()->menuId($menuId)->siteId($siteId)->status(null)->orderBy(['structureelements.lft' => SORT_ASC])->all();

        // CP queries don't wire hierarchy, so set parents in memory rather than querying each node's parent
        return Navigation::$plugin->getNodeRead()->assembleNodeHierarchy($nodes, true, false);
    }

    private function _getMenuContentContext(int $menuId, int $siteId): array
    {
        $nav = Navigation::$plugin->getMenus()->getMenuById($menuId);

        if (!$nav) {
            throw new BadRequestHttpException("Invalid menu ID: $menuId");
        }

        MenuAuth::requireManageMenuSite($this, $nav, $siteId);

        $site = Craft::$app->getSites()->getSiteById($siteId);

        if (!$site || !ArrayHelper::firstWhere($nav->getSites(), 'id', $siteId)) {
            throw new BadRequestHttpException("Invalid site ID: $siteId");
        }

        $menuElement = Menu::find()->id($menuId)->siteId($siteId)->status(null)->one();

        if (!$menuElement) {
            throw new NotFoundHttpException('Menu element not found.');
        }

        $fieldLayout = MenuContentFieldLayout::withoutTitle($menuElement->getFieldLayout());

        if (!$fieldLayout || !MenuContentFieldLayout::hasCustomFields($fieldLayout)) {
            throw new NotFoundHttpException('Menu content fields not found.');
        }

        return [$menuElement, $fieldLayout];
    }
}
