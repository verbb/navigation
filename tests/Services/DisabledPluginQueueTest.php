<?php

declare(strict_types=1);

use craft\queue\jobs\ApplyNewPropagationMethod;
use craft\queue\jobs\PropagateElements;
use craft\queue\jobs\ResaveElements;
use Tests\Support\Fixtures\NavigationFixtureFactory;
use verbb\navigation\elements\Menu;
use verbb\navigation\elements\Node;
use verbb\navigation\Navigation;

// Craft doesn’t load a disabled plugin, so it has no instance or translations.
function whileNavigationIsDisabled(Closure $callback): mixed
{
    $plugin = Navigation::$plugin;
    $i18n = Craft::$app->getI18n();
    $translations = $i18n->translations['navigation'];

    Navigation::$plugin = null;
    unset($i18n->translations['navigation']);

    try {
        return $callback();
    } finally {
        Navigation::$plugin = $plugin;
        $i18n->translations['navigation'] = $translations;
    }
}

it('names its elements for Craft’s own jobs while Navigation is disabled', function(string $elementType, array $names) {
    $getNames = fn(): array => [$elementType::displayName(), $elementType::lowerDisplayName(), $elementType::pluralDisplayName(), $elementType::pluralLowerDisplayName()];

    expect($getNames())->toBe($names)
        ->and(whileNavigationIsDisabled($getNames))->toBe($names);
})->with([
    'nodes' => [Node::class, ['Node', 'node', 'Nodes', 'nodes']],
    'menus' => [Menu::class, ['Menu', 'menu', 'Menus', 'menus']],
]);

it('keeps Craft’s own jobs without stopping the queue while Navigation is disabled', function(string $jobClass, array $config) {
    $queue = Craft::$app->getQueue();
    $id = $queue->push(new $jobClass($config));

    try {
        whileNavigationIsDisabled(function() use ($queue, $id) {
            expect($queue->executeJob($id))->toBeTrue()
                ->and($queue->isFailed($id))->toBeTrue('The job is kept, rather than finishing without doing anything.');
        });
    } finally {
        $queue->release($id);
    }
})->with([
    'nodes resaved for a menu' => [ResaveElements::class, ['description' => 'Resaving nodes', 'elementType' => Node::class, 'criteria' => ['menuId' => 999999, 'status' => null]]],
    'nodes with a new propagation method' => [ApplyNewPropagationMethod::class, ['elementType' => Node::class, 'criteria' => ['menuId' => 999999]]],
    'nodes propagated' => [PropagateElements::class, ['elementType' => Node::class, 'criteria' => ['menuId' => 999999]]],
]);

it('keeps Craft’s own jobs for menus without stopping the queue while Navigation is disabled', function(string $jobClass) {
    $queue = Craft::$app->getQueue();
    // Menus can still be loaded without Navigation, so the job has to find one before it fails.
    $menu = Menu::find()->handle(NavigationFixtureFactory::menu()->handle)->one();
    $id = $queue->push(new $jobClass(['elementType' => Menu::class, 'criteria' => ['id' => $menu->id]]));

    try {
        whileNavigationIsDisabled(function() use ($queue, $id) {
            expect($queue->executeJob($id))->toBeTrue()
                ->and($queue->isFailed($id))->toBeTrue('The job is kept, rather than finishing without saving the menu.');
        });
    } finally {
        $queue->release($id);
    }
})->with([
    'resaved' => [ResaveElements::class],
    'propagated' => [PropagateElements::class],
]);
