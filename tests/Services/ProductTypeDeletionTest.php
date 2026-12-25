<?php

declare(strict_types=1);

use craft\events\ConfigEvent;
use craft\services\ProjectConfig;
use verbb\navigation\Navigation;
use verbb\navigation\services\Nodes;

// Commerce isn't installed in the test app, so this stands in for the plugin and its product types.
class ProductTypeDeletionCommerceStub
{
    public static ?object $productTypes = null;

    public static function getInstance(): self
    {
        return new self();
    }

    public function getProductTypes(): object
    {
        return self::$productTypes;
    }
}

it('removes Dynamic nodes for a product type that Commerce has already deleted', function() {
    if (class_exists('craft\\commerce\\Plugin')) {
        $this->markTestSkipped('Commerce is installed.');
    }

    class_alias(ProductTypeDeletionCommerceStub::class, 'craft\\commerce\\Plugin');

    $uid = 'a3c9f0b2-6d1e-4c57-9f38-2b7e5d4c1a60';
    $productTypes = new class() {
        public array $types = [];

        public function getProductTypeByUid(string $uid): ?object
        {
            return $this->types[$uid] ?? null;
        }
    };
    $productTypes->types[$uid] = (object)['id' => 42, 'uid' => $uid];
    ProductTypeDeletionCommerceStub::$productTypes = $productTypes;

    $nodes = new class() extends Nodes {
        public array $deletedProductTypeIds = [];

        public function onDeleteProductType(int $productTypeId): void
        {
            $this->deletedProductTypeIds[] = $productTypeId;
        }
    };

    $plugins = Craft::$app->getPlugins();
    $pluginInfo = new ReflectionProperty($plugins, '_storedPluginInfo');
    $originalPluginInfo = $pluginInfo->getValue($plugins);
    $originalProjectConfig = Craft::$app->getProjectConfig();
    $originalNodes = Navigation::$plugin->getNodes();

    try {
        $pluginInfo->setValue($plugins, ['commerce' => ['enabled' => true]] + $originalPluginInfo);
        Navigation::$plugin->set('nodes', $nodes);

        // A separate instance keeps these handlers out of the other tests.
        $projectConfig = new ProjectConfig();
        Craft::$app->set('projectConfig', $projectConfig);

        // Craft loads plugins by handle, so Commerce's handler is registered first.
        $projectConfig->onRemove('commerce.productTypes.{uid}', function(ConfigEvent $event) use ($productTypes): void {
            unset($productTypes->types[$event->tokenMatches[0]]);
        });

        (new ReflectionMethod(Navigation::class, '_registerCommerceEventHandlers'))->invoke(Navigation::$plugin);

        $projectConfig->trigger(ProjectConfig::EVENT_REMOVE_ITEM, new ConfigEvent([
            'path' => 'commerce.productTypes.' . $uid,
            'oldValue' => ['name' => 'Shirts', 'handle' => 'shirts'],
        ]));

        expect($productTypes->types)->toBe([])
            ->and($nodes->deletedProductTypeIds)->toBe([42]);
    } finally {
        $pluginInfo->setValue($plugins, $originalPluginInfo);
        Navigation::$plugin->set('nodes', $originalNodes);
        Craft::$app->set('projectConfig', $originalProjectConfig);
    }
});
