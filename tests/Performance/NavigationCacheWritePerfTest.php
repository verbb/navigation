<?php

declare(strict_types=1);

use craft\elements\Asset;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Assets;
use craft\fields\Categories;
use craft\fields\Entries;
use craft\fields\PlainText;
use craft\fs\Local;
use craft\helpers\FileHelper;
use craft\models\FieldLayoutTab;
use craft\models\Volume;
use Tests\Support\Fixtures\NavigationFixtureFactory;
use Tests\Support\Performance\QueryProfiler;
use Tests\Support\WebRequestSimulator;
use verbb\navigation\Navigation;
use verbb\navigation\services\NavigationCache;
use verbb\navigation\variables\NavigationVariable;

// A cold front-end read fetches the menu and writes it to the cache. Comparing a small
// and a large menu with the same fields catches per-node costs that a single absolute
// query count would hide, such as serializing a relation field for each node.
it('keeps cold cache writes constant as menus with relation fields grow', function(string $profile) {
    $settings = Navigation::$plugin->getSettings();
    $previous = [$settings->cacheMode, $settings->cacheProfile];
    $settings->cacheMode = NavigationCache::MODE_AUTO;
    $settings->cacheProfile = $profile;

    $handle = 'cacheWritePerf' . uniqid();
    $path = Craft::getAlias('@webroot') . '/' . $handle;
    $filesystem = new Local(['name' => 'Cache write files', 'handle' => $handle, 'path' => $path, 'hasUrls' => true, 'url' => 'https://files.test/']);
    $volume = new Volume(['name' => 'Cache write volume', 'handle' => $handle, 'fsHandle' => $handle]);

    try {
        expect(Craft::$app->getFs()->saveFilesystem($filesystem))->toBeTrue();
        expect(Craft::$app->getVolumes()->saveVolume($volume))->toBeTrue();

        $section = NavigationFixtureFactory::entrySection();
        $group = NavigationFixtureFactory::categoryGroup();
        $entries = NavigationFixtureFactory::entries(3, $section);
        $categories = NavigationFixtureFactory::categories(2, $group);
        $assets = [];

        for ($i = 1; $i <= 2; $i++) {
            $temporary = tempnam(sys_get_temp_dir(), 'navigation-cache-write-');
            file_put_contents($temporary, "Cache write asset {$i}");
            $asset = new Asset([
                'volumeId' => $volume->id,
                'newFolderId' => Craft::$app->getAssets()->getRootFolderByVolumeId($volume->id)->id,
                'tempFilePath' => $temporary,
                'filename' => "cache-write-{$i}.txt",
                'title' => "Cache write asset {$i}",
            ]);
            expect(Craft::$app->getElements()->saveElement($asset))->toBeTrue();
            $assets[] = $asset;
        }

        $fields = [
            'entries' => new Entries(['name' => 'Perf entries', 'handle' => 'perfEntries' . uniqid(), 'sources' => ['section:' . $section->uid]]),
            'categories' => new Categories(['name' => 'Perf categories', 'handle' => 'perfCategories' . uniqid(), 'source' => 'group:' . $group->uid, 'maintainHierarchy' => true]),
            'assets' => new Assets(['name' => 'Perf assets', 'handle' => 'perfAssets' . uniqid(), 'sources' => ['volume:' . $volume->uid]]),
            'text' => new PlainText(['name' => 'Perf text', 'handle' => 'perfText' . uniqid()]),
        ];

        foreach ($fields as $field) {
            expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
        }

        $values = [
            $fields['entries']->handle => array_map(fn($entry) => $entry->id, $entries),
            $fields['categories']->handle => array_map(fn($category) => $category->id, $categories),
            $fields['assets']->handle => array_map(fn($asset) => $asset->id, $assets),
            $fields['text']->handle => 'Mega menu copy',
        ];

        $site = Craft::$app->getSites()->getPrimarySite();
        $variable = new NavigationVariable();
        $profiles = [];

        foreach ([5, 20] as $count) {
            $menu = NavigationFixtureFactory::menu();
            $layout = $menu->getFieldLayout();
            $layout->setTabs([new FieldLayoutTab([
                'layout' => $layout,
                'name' => 'Content',
                'elements' => array_map(fn($field) => ['type' => CustomField::class, 'fieldUid' => $field->uid], array_values($fields)),
            ])]);
            expect(Navigation::$plugin->getMenus()->saveMenu($menu))->toBeTrue();

            for ($i = 1; $i <= $count; $i++) {
                $node = NavigationFixtureFactory::customNode($menu, "Item {$i}", "/item-{$i}");
                $node->setFieldValues($values);
                expect(Craft::$app->getElements()->saveElement($node))->toBeTrue();
            }

            $criteria = ['handle' => $menu->handle, 'siteId' => $site->id];

            WebRequestSimulator::withAbsoluteUrl($site->getBaseUrl(), function() use ($variable, $criteria, $count, &$profiles) {
                $profiles[$count] = [
                    'cold' => QueryProfiler::profile(fn() => $variable->nodes($criteria)->all()),
                    'warm' => QueryProfiler::profile(fn() => $variable->nodes($criteria)->all()),
                ];
            });

            expect($profiles[$count]['cold']['resultSize'])->toBe($count);
            expect($profiles[$count]['warm']['queries'])->toBe(0);
        }

        fwrite(STDERR, "\nNavigation cache write baseline ({$profile}): " . json_encode(array_map(fn($run) => [
            'cold' => $run['cold']['queries'],
            'warm' => $run['warm']['queries'],
            'topPatterns' => $run['cold']['topPatterns'],
        ], $profiles), JSON_PRETTY_PRINT) . "\n");

        expect($profiles[20]['cold']['queries'])->toBe($profiles[5]['cold']['queries']);
    } finally {
        [$settings->cacheMode, $settings->cacheProfile] = $previous;

        if ($volume->id) {
            Craft::$app->getVolumes()->deleteVolume($volume);
        }

        Craft::$app->getFs()->removeFilesystem($filesystem);
        FileHelper::removeDirectory($path);
    }
})->with([
    'standard' => NavigationCache::PROFILE_STANDARD,
    'full' => NavigationCache::PROFILE_FULL,
])->group('perf');
