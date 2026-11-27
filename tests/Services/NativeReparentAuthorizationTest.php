<?php

use craft\elements\User;
use Tests\Support\Fixtures\NavigationFixtureFactory as F;
use verbb\navigation\elements\Node;
use verbb\navigation\Navigation as N;

/** A live parent with a child staged by another editor, as in the builder's ownership tests. */
function nativeReparentFixture(bool $ownedByActor = false): array
{
    $menu = F::menu();
    $parent = F::customNode($menu, 'Parent', '/parent');
    $child = F::customNode($menu, 'Pending child', '/pending-child', $parent);
    $target = F::customNode($menu, 'Target', '/target');
    $child->setPendingPublish(true);
    $child->enabled = false;
    expect(Craft::$app->getElements()->saveElement($child))->toBeTrue();

    $owner = $ownedByActor ? User::find()->admin()->one() : new User(['username' => uniqid('owner'), 'email' => uniqid('owner') . '@example.test']);

    if (!$owner->id) {
        expect(Craft::$app->getElements()->saveElement($owner))->toBeTrue();
    }

    $sessions = N::$plugin->getBuildSessions();
    $sessions->stageAddedNodes($sessions->getOrCreate($menu->id, $child->siteId, $owner->id), [$child->id]);

    return [$menu, $parent, $child, $target];
}

function nativeReparentLoad(Node $node): Node
{
    return Node::find()->id($node->id)->siteId($node->siteId)->status(null)->one();
}

it('refuses a native save that moves another editors pending descendant', function() {
    [$menu, $parent, $child, $target] = nativeReparentFixture();

    boundaryRequest(function() use ($parent, $target) {
        $user = Craft::$app->getUser()->getIdentity();

        // elements/save applies the posted parent before checking canSave().
        $moved = nativeReparentLoad($parent);
        $moved->setParentId($target->id);
        expect(Craft::$app->getElements()->canSave($moved, $user))->toBeFalse();

        // The slideout saves a provisional draft, then applies it.
        $draft = Craft::$app->getDrafts()->createDraft(nativeReparentLoad($parent), $user->id, null, null, [], true);
        $draft->setParentId($target->id);
        expect(Craft::$app->getElements()->canSave($draft, $user))->toBeFalse();

        // Edits that keep the node where it is stay available.
        $unchanged = nativeReparentLoad($parent);
        $unchanged->title = 'Renamed parent';
        expect(Craft::$app->getElements()->canSave($unchanged, $user))->toBeTrue();

        $samePlace = nativeReparentLoad($parent);
        $samePlace->setParentId(null);
        expect(Craft::$app->getElements()->canSave($samePlace, $user))->toBeTrue();

        // A node with no staged descendants can still be moved.
        $leaf = nativeReparentLoad($target);
        $leaf->setParentId($parent->id);
        expect(Craft::$app->getElements()->canSave($leaf, $user))->toBeTrue();
    });

    expect(nativeReparentLoad($parent)->level)->toBe(1);
    expect(nativeReparentLoad($child)->level)->toBe(2);
});

it('lets the pending owner move a subtree through a native save', function() {
    [$menu, $parent, $child, $target] = nativeReparentFixture(true);

    boundaryRequest(function() use ($parent, $target) {
        $user = Craft::$app->getUser()->getIdentity();
        $moved = nativeReparentLoad($parent);
        $moved->setParentId($target->id);
        expect(Craft::$app->getElements()->canSave($moved, $user))->toBeTrue();
        expect(Craft::$app->getElements()->saveElement($moved))->toBeTrue();
    });

    expect(nativeReparentLoad($parent)->level)->toBe(2);
    expect(nativeReparentLoad($child)->level)->toBe(3);
});

it('allows a native save of a nested node that keeps its parent', function() {
    $menu = F::menu();
    $grandparent = F::customNode($menu, 'Grandparent', '/grandparent');
    $parent = F::customNode($menu, 'Nested parent', '/nested-parent', $grandparent);
    $child = F::customNode($menu, 'Pending child', '/pending-child', $parent);
    $child->setPendingPublish(true);
    $child->enabled = false;
    expect(Craft::$app->getElements()->saveElement($child))->toBeTrue();

    $owner = new User(['username' => uniqid('owner'), 'email' => uniqid('owner') . '@example.test']);
    expect(Craft::$app->getElements()->saveElement($owner))->toBeTrue();
    $sessions = N::$plugin->getBuildSessions();
    $sessions->stageAddedNodes($sessions->getOrCreate($menu->id, $child->siteId, $owner->id), [$child->id]);

    boundaryRequest(function() use ($parent) {
        $user = Craft::$app->getUser()->getIdentity();

        // A provisional draft takes its canonical node's position, so a rename isn't a move.
        $draft = Craft::$app->getDrafts()->createDraft(nativeReparentLoad($parent), $user->id, null, null, [], true);
        $draft->title = 'Renamed nested parent';
        expect(Craft::$app->getElements()->canSave($draft, $user))->toBeTrue();

        // Moving it to the root still carries the pending child, so it's refused.
        $moved = nativeReparentLoad($parent);
        $moved->setParentId(null);
        expect(Craft::$app->getElements()->canSave($moved, $user))->toBeFalse();
    });
});

it('checks staged descendants at any depth, and only while staging is on', function() {
    $menu = F::menu();
    $parent = F::customNode($menu, 'Deep parent', '/deep-parent');
    $middle = F::customNode($menu, 'Live middle', '/live-middle', $parent);
    $grandchild = F::customNode($menu, 'Pending grandchild', '/pending-grandchild', $middle);
    $target = F::customNode($menu, 'Deep target', '/deep-target');
    $grandchild->setPendingPublish(true);
    $grandchild->enabled = false;
    expect(Craft::$app->getElements()->saveElement($grandchild))->toBeTrue();

    $owner = new User(['username' => uniqid('owner'), 'email' => uniqid('owner') . '@example.test']);
    expect(Craft::$app->getElements()->saveElement($owner))->toBeTrue();
    $sessions = N::$plugin->getBuildSessions();
    $sessions->stageAddedNodes($sessions->getOrCreate($menu->id, $grandchild->siteId, $owner->id), [$grandchild->id]);

    $settings = N::$plugin->getSettings();
    $original = $settings->builderLiveStructure;

    try {
        boundaryRequest(function() use ($parent, $target, $settings) {
            $user = Craft::$app->getUser()->getIdentity();
            $moved = nativeReparentLoad($parent);
            $moved->setParentId($target->id);
            expect(Craft::$app->getElements()->canSave($moved, $user))->toBeFalse();

            // Live-structure mode has no staged work to protect, as in builder moves.
            $settings->builderLiveStructure = true;
            $moved = nativeReparentLoad($parent);
            $moved->setParentId($target->id);
            expect(Craft::$app->getElements()->canSave($moved, $user))->toBeTrue();
        });
    } finally {
        $settings->builderLiveStructure = $original;
    }
});
