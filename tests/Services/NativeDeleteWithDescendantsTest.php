<?php

use craft\controllers\DeleteElementsController;
use craft\elements\User;
use Tests\Support\Fixtures\NavigationFixtureFactory as F;
use verbb\navigation\elementactions\StageDelete;
use verbb\navigation\elements\Node;
use verbb\navigation\Navigation as N;
use yii\web\BadRequestHttpException;

/** A live parent with a child added in another editor's build session, as in the reparent tests. */
function nativeDeleteFixture(bool $ownedByActor = false): array
{
    $menu = F::menu();
    $parent = F::customNode($menu, 'Parent', '/parent');
    $child = F::customNode($menu, 'Pending child', '/pending-child', $parent);
    $child->setPendingPublish(true);
    $child->enabled = false;
    expect(Craft::$app->getElements()->saveElement($child))->toBeTrue();

    $owner = $ownedByActor ? User::find()->admin()->one() : new User(['username' => uniqid('owner'), 'email' => uniqid('owner') . '@example.test']);

    if (!$owner->id) {
        expect(Craft::$app->getElements()->saveElement($owner))->toBeTrue();
    }

    $sessions = N::$plugin->getBuildSessions();
    $sessions->stageAddedNodes($sessions->getOrCreate($menu->id, $child->siteId, $owner->id), [$child->id]);

    return [$menu, $parent, $child];
}

function nativeDeleteLoad(Node $node, bool $trashed = false): ?Node
{
    return Node::find()->id($node->id)->siteId($node->siteId)->status(null)->trashed($trashed)->one();
}

/** Runs Craft's own delete-elements/delete action, as the element deletion modal posts it. */
function nativeDeleteRequest(Node $node, bool $withDescendants): mixed
{
    return boundaryRequest(function() use ($node, $withDescendants) {
        $request = Craft::$app->getRequest();
        $wasCpRequest = $request->getIsCpRequest();
        $previousUser = Craft::$app->getUser();
        $request->setIsCpRequest(true);

        // The console app requires its user type, while Sites reads the web session key on CP
        // requests (as in the builder performance test).
        $user = new class extends craft\console\User {
            public string $idParam = '__id';
        };
        Craft::$app->set('user', $user);
        $user->setIdentity($previousUser->getIdentity());
        $request->setBodyParams(array_filter([
            'elementType' => Node::class,
            'elementIds' => [$node->id],
            'siteId' => $node->siteId,
            'withDescendants' => $withDescendants ? '1' : null,
        ]));

        try {
            $controller = new DeleteElementsController('delete-elements', Craft::$app);
            $controller->enableCsrfValidation = false;

            return $controller->runAction('delete');
        } finally {
            Craft::$app->set('user', $previousUser);
            $request->setIsCpRequest($wasCpRequest);
        }
    });
}

function nativeDeleteStageAction(Node ...$nodes): array
{
    return boundaryRequest(function() use ($nodes) {
        $action = Craft::$app->getElements()->createAction([
            'type' => StageDelete::class,
            'elementType' => Node::class,
            'withDescendants' => true,
        ]);
        $query = Node::find()->id(array_map(fn(Node $node) => $node->id, $nodes))->siteId($nodes[0]->siteId)->status(null);

        return [$action->performAction($query), $action->getMessage()];
    });
}

it('refuses a native delete with descendants while another editor has unsaved nodes beneath', function() {
    [$menu, $parent, $child] = nativeDeleteFixture();

    $error = null;

    try {
        nativeDeleteRequest($parent, true);
    } catch (BadRequestHttpException $e) {
        $error = $e;
    }

    // Nothing is deleted, and the pending child stays where its editor put it.
    expect(nativeDeleteLoad($child)->getParentId())->toBe($parent->id);
    expect(nativeDeleteLoad($child)->level)->toBe(2);
    expect(nativeDeleteLoad($parent))->not->toBeNull();
    expect($error?->getMessage())->toBe('Couldn’t delete the node with its descendants, because another editor has unsaved changes beneath it.');
});

/** Fires only the before-action event, so the hook is checked without Craft deleting anything. */
function nativeDeleteHook(array $params): void
{
    boundaryRequest(function() use ($params) {
        Craft::$app->getRequest()->setBodyParams($params);
        $controller = new DeleteElementsController('delete-elements', Craft::$app);
        $controller->trigger($controller::EVENT_BEFORE_ACTION, new yii\base\ActionEvent($controller->createAction('delete')));
    });
}

it('refuses the staged delete with descendants action while another editor has unsaved nodes beneath', function() {
    [$menu, $parent, $child] = nativeDeleteFixture();

    [$success, $message] = nativeDeleteStageAction($parent);

    expect($success)->toBeFalse();
    expect($message)->toBe('Couldn’t delete the node with its descendants, because another editor has unsaved changes beneath it.');

    // The parent isn't staged for deletion on its own.
    expect(nativeDeleteLoad($parent)->getIsPendingDelete())->toBeFalse();
    expect(nativeDeleteLoad($child)->getParentId())->toBe($parent->id);
});

it('keeps the native single node delete immediate', function() {
    [$menu, $parent, $child] = nativeDeleteFixture();

    nativeDeleteRequest($parent, false);

    // The node editor's Delete node still deletes at once, and the child is promoted as before.
    expect(nativeDeleteLoad($parent))->toBeNull();
    expect(nativeDeleteLoad($parent, true))->not->toBeNull();
    expect(nativeDeleteLoad($child)->level)->toBe(1);
});

it('lets the pending owner delete a subtree with descendants', function() {
    [$menu, $parent, $child] = nativeDeleteFixture(true);

    nativeDeleteRequest($parent, true);

    expect(nativeDeleteLoad($parent))->toBeNull();
    expect(nativeDeleteLoad($child))->toBeNull();
});

it('stages a delete with descendants when nobody else has unsaved nodes beneath', function() {
    $menu = F::menu();
    $parent = F::customNode($menu, 'Parent', '/parent');
    $child = F::customNode($menu, 'Live child', '/live-child', $parent);

    [$success] = nativeDeleteStageAction($parent);

    expect($success)->toBeTrue();
    expect(nativeDeleteLoad($parent)->getIsPendingDelete())->toBeTrue();
    expect(nativeDeleteLoad($child)->getIsPendingDelete())->toBeTrue();
});

it('allows a native delete with descendants in live structure mode', function() {
    [$menu, $parent, $child] = nativeDeleteFixture();
    $settings = N::$plugin->getSettings();
    $original = $settings->builderLiveStructure;

    try {
        // Without staging there is no unsaved work to protect, as in builder deletes.
        $settings->builderLiveStructure = true;
        nativeDeleteRequest($parent, true);
    } finally {
        $settings->builderLiveStructure = $original;
    }

    expect(nativeDeleteLoad($parent))->toBeNull();
});

it('stages nothing from a multi-node selection when one node has another editors unsaved nodes beneath', function() {
    [$menu, $blocked, $child] = nativeDeleteFixture();
    $free = F::customNode($menu, 'Free parent', '/free-parent');
    $freeChild = F::customNode($menu, 'Free child', '/free-child', $free);

    [$success, $message] = nativeDeleteStageAction($free, $blocked);

    expect($success)->toBeFalse();
    expect($message)->toBe('Couldn’t delete the node with its descendants, because another editor has unsaved changes beneath it.');

    // The check runs before staging, so the unblocked subtree isn't staged either.
    foreach ([$free, $freeChild, $blocked] as $node) {
        expect(nativeDeleteLoad($node)->getIsPendingDelete())->toBeFalse();
    }

    expect(nativeDeleteLoad($child)->getParentId())->toBe($blocked->id);
});

it('leaves other element types and hard deletes to Craft', function() {
    [$menu, $parent, $child] = nativeDeleteFixture();
    $params = ['elementIds' => [$parent->id], 'siteId' => $parent->siteId, 'withDescendants' => '1'];

    // Control: the same node with descendants is refused.
    expect(fn() => nativeDeleteHook($params + ['elementType' => Node::class]))->toThrow(BadRequestHttpException::class);

    // Another element type, even with a blocked node's ID, passes through untouched.
    nativeDeleteHook($params + ['elementType' => User::class]);
    nativeDeleteHook($params + ['elementType' => craft\elements\Entry::class]);

    // A hard delete ignores descendants in Craft, so the hook leaves it alone.
    nativeDeleteHook($params + ['elementType' => Node::class, 'hardDelete' => '1']);

    expect(nativeDeleteLoad($parent))->not->toBeNull();
    expect(nativeDeleteLoad($child)->getParentId())->toBe($parent->id);
});
