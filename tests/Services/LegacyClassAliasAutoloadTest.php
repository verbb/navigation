<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;

// Craft runs bootstrap modules before it loads plugins, so the Navigation 3 class names must
// resolve through Composer alone. A separate PHP process loads only the autoloader, as a
// module's init() would see it, without Craft or the plugin being initialised.
function legacyAliasProbe(): array
{
    $autoload = dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2) . '/autoload.php';

    $script = <<<'PHP'
        require $argv[1];

        $result = [];

        foreach ([
            'verbb\navigation\models\Nav' => 'verbb\navigation\models\MenuSettings',
            'verbb\navigation\services\Navs' => 'verbb\navigation\services\Menus',
            'verbb\navigation\events\NavEvent' => 'verbb\navigation\events\MenuEvent',
        ] as $legacy => $current) {
            $result[$legacy] = class_exists($legacy) ? (new ReflectionClass($legacy))->getName() : null;
        }

        $result['constant'] = class_exists('verbb\navigation\services\Navs') ? constant('verbb\navigation\services\Navs::EVENT_BEFORE_SAVE_NAV') : null;

        echo json_encode($result);
        PHP;

    $process = proc_open([PHP_BINARY, '-r', $script, $autoload], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);

    expect($exitCode)->toBe(0, $stderr);

    return json_decode($stdout, true);
}

it('autoloads the Navigation 3 class aliases before the plugin initialises', function() {
    $result = legacyAliasProbe();

    expect($result['verbb\navigation\models\Nav'])->toBe('verbb\navigation\models\MenuSettings')
        ->and($result['verbb\navigation\services\Navs'])->toBe('verbb\navigation\services\Menus')
        ->and($result['verbb\navigation\events\NavEvent'])->toBe('verbb\navigation\events\MenuEvent')
        ->and($result['constant'])->toBe('beforeSaveMenu');
});

it('keeps the Navigation 3 class aliases after the plugin initialises', function() {
    expect(class_exists('verbb\navigation\services\Navs', false))->toBeTrue()
        ->and((new ReflectionClass('verbb\navigation\services\Navs'))->getName())->toBe('verbb\navigation\services\Menus')
        ->and((new ReflectionClass('verbb\navigation\models\Nav'))->getName())->toBe('verbb\navigation\models\MenuSettings')
        ->and((new ReflectionClass('verbb\navigation\events\NavEvent'))->getName())->toBe('verbb\navigation\events\MenuEvent');
});
