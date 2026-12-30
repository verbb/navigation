<?php

declare(strict_types=1);

use craft\queue\jobs\ApplyNewPropagationMethod;
use craft\queue\jobs\ResaveElements;
use Tests\Support\Fixtures\NavigationFixtureFactory;
use verbb\navigation\models\MenuSettings;
use verbb\navigation\Navigation;

it('names the job queued for a saved menu after the menu', function(string $jobClass, array $changes, string $description, string $name) {
    $menu = clone NavigationFixtureFactory::menu();
    $queue = Craft::$app->getQueue();
    $getJobIds = fn(): array => array_column($queue->getJobInfo(), 'id');
    $previousIds = $getJobIds();

    Craft::configure($menu, ['name' => $name] + $changes);
    expect(Navigation::$plugin->getMenus()->saveMenu($menu))->toBeTrue();

    $jobs = [];

    foreach (array_diff($getJobIds(), $previousIds) as $id) {
        $details = $queue->getJobDetails((string)$id);

        if ($details['job'] instanceof $jobClass) {
            $jobs[] = $details['description'];
        }

        $queue->release((string)$id);
    }

    expect($jobs)->toBe([str_replace('MENU', $name, $description)]);
})->with([
    'new propagation method' => [ApplyNewPropagationMethod::class, ['propagationMethod' => MenuSettings::PROPAGATION_METHOD_NONE], 'Applying new propagation method to MENU nodes'],
    'resaved nodes' => [ResaveElements::class, ['handle' => 'renamedMenu'], 'Resaving MENU nodes'],
])->with([
    'plain name' => 'Main menu',
    'apostrophe' => 'Men’s & kid\'s menu',
    'braces' => 'Main {nav} {menu} {0} {n, plural}',
]);
