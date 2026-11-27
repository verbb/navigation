<?php

use craft\elements\Entry;
use Tests\Support\Fixtures\NavigationFixtureFactory as F;
use verbb\navigation\controllers\NodesController;
use verbb\navigation\elements\Node;
use verbb\navigation\models\MenuSettings;
use verbb\navigation\Navigation as N;
use verbb\navigation\nodetypes\Entry as EntryNode;

/** Adds an entry node the way the builder does, publishing it when staging is on. */
function linkedInitialStatusAdd(MenuSettings $menu, Entry $entry, bool $live): Node
{
    $settings = N::$plugin->getSettings();
    $original = $settings->builderLiveStructure;
    $settings->builderLiveStructure = $live;
    $siteId = Craft::$app->getSites()->getPrimarySite()->id;

    try {
        boundaryRequest(function() use ($menu, $entry, $live, $siteId) {
            Craft::$app->getRequest()->setBodyParams(['nodes' => [[
                'menuId' => $menu->id,
                'siteId' => $siteId,
                'type' => EntryNode::class,
                'elementId' => $entry->id,
                'elementSiteId' => $siteId,
                'title' => 'Linked entry',
                'enabledForPropagatedSites' => true,
            ]]]);
            expect((new NodesController('nodes', N::$plugin))->actionAddNodes()->statusCode)->toBe(200);

            if (!$live) {
                $buildSessions = N::$plugin->getBuildSessions();
                $result = $buildSessions->publish($buildSessions->getSession($menu->id, $siteId));
                expect($result['publishedCount'])->toBe(1);
            }
        });
    } finally {
        $settings->builderLiveStructure = $original;
    }

    return Node::find()->menuId($menu->id)->elementId($entry->id)->siteId($siteId)->status(null)->one();
}

function linkedInitialStatusVisible(Node $node, int $siteId): bool
{
    $localized = Node::find()->id($node->id)->siteId($siteId)->status(null)->one();

    return $localized && $localized->enabled && $localized->getEnabledForSite();
}

it('starts a new link disabled when its entry is already disabled', function(bool $live) {
    $menu = F::menu(null, MenuSettings::PROPAGATION_METHOD_NONE);
    [$disabled, $control] = F::entries(2);
    $disabled->enabled = false;
    expect(Craft::$app->getElements()->saveElement($disabled))->toBeTrue();
    $siteId = Craft::$app->getSites()->getPrimarySite()->id;

    $disabledNode = linkedInitialStatusAdd($menu, $disabled, $live);
    $controlNode = linkedInitialStatusAdd($menu, $control, $live);

    expect(linkedInitialStatusVisible($disabledNode, $siteId))->toBeFalse();
    expect(linkedInitialStatusVisible($controlNode, $siteId))->toBeTrue();
    expect(array_map(fn($node) => $node->title, Node::find()->menuId($menu->id)->all()))->toBe(['Linked entry']);

    // The link then follows the entry, as it would had the entry been disabled after linking.
    $disabled->enabled = true;
    expect(Craft::$app->getElements()->saveElement($disabled))->toBeTrue();
    expect(linkedInitialStatusVisible($disabledNode, $siteId))->toBeTrue();
})->with(['staged' => false, 'live' => true]);

it('starts each propagated site from the entry status on that site', function(bool $live) {
    $secondary = F::secondarySite();
    $primaryId = Craft::$app->getSites()->getPrimarySite()->id;
    $menu = F::menu();
    $entry = F::entries(1, F::entrySection())[0];
    $localized = Entry::find()->id($entry->id)->siteId($secondary->id)->status(null)->one();
    expect($localized)->not->toBeNull();
    $localized->setEnabledForSite(false);
    expect(Craft::$app->getElements()->saveElement($localized))->toBeTrue();

    $node = linkedInitialStatusAdd($menu, $entry, $live);

    expect(linkedInitialStatusVisible($node, $primaryId))->toBeTrue();
    expect(linkedInitialStatusVisible($node, $secondary->id))->toBeFalse();

    $localized = Entry::find()->id($entry->id)->siteId($secondary->id)->status(null)->one();
    $localized->setEnabledForSite(true);
    expect(Craft::$app->getElements()->saveElement($localized))->toBeTrue();
    expect(linkedInitialStatusVisible($node, $secondary->id))->toBeTrue();
})->with(['staged' => false, 'live' => true]);

it('follows the entry in a propagating menu enabled for one site only', function(bool $live) {
    $secondary = F::secondarySite();
    $primaryId = Craft::$app->getSites()->getPrimarySite()->id;
    $menu = F::menu();
    $settings = $menu->getSiteSettings();
    $settings[$secondary->id]->enabled = false;
    $menu->setSiteSettings($settings);
    expect(N::$plugin->getMenus()->saveMenu($menu))->toBeTrue();
    $menu = N::$plugin->getMenus()->getMenuById($menu->id);
    $entry = F::entries(1)[0];
    $entry->enabled = false;
    expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();

    $node = linkedInitialStatusAdd($menu, $entry, $live);
    expect(linkedInitialStatusVisible($node, $primaryId))->toBeFalse();

    // Status sync treats a node with one supported site as single-site, so it must be able to enable it again.
    $entry->enabled = true;
    expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();
    expect(linkedInitialStatusVisible($node, $primaryId))->toBeTrue();
})->with(['staged' => false, 'live' => true]);

it('keeps an explicitly disabled new link disabled when its entry is enabled', function() {
    $menu = F::menu(null, MenuSettings::PROPAGATION_METHOD_NONE);
    $entry = F::entries(1)[0];
    $node = new Node([
        'menuId' => $menu->id,
        'siteId' => $entry->siteId,
        'type' => EntryNode::class,
        'elementId' => $entry->id,
        'title' => 'Authored disabled link',
        'enabled' => false,
    ]);
    expect(Craft::$app->getElements()->saveElement($node))->toBeTrue();
    expect(linkedInitialStatusVisible($node, $entry->siteId))->toBeFalse();
});
