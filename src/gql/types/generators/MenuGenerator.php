<?php
namespace verbb\navigation\gql\types\generators;

use verbb\navigation\Navigation;
use verbb\navigation\elements\Menu;
use verbb\navigation\gql\types\MenuType;
use verbb\navigation\helpers\Gql as NavigationGqlHelper;

use Craft;
use craft\gql\base\Generator;
use craft\gql\base\GeneratorInterface;
use craft\gql\base\SingleGeneratorInterface;
use craft\gql\GqlEntityRegistry;
use craft\gql\interfaces\Element;

use GraphQL\Type\Definition\Type;

class MenuGenerator extends Generator implements GeneratorInterface, SingleGeneratorInterface
{
    // Static Methods
    // =========================================================================

    public static function generateTypes(mixed $context = null): array
    {
        $gqlTypes = [];
        $navs = [];

        // Craft builds the schema on every uncached GraphQL request, so check scope from the menu
        // settings first and load only the menus the schema can see. The settings UID is the
        // `navigation_menus` UID the element's scope uses.
        foreach (Navigation::$plugin->getMenus()->getAllMenus() as $nav) {
            $requiredContexts = Menu::gqlScopesByContext($nav);

            if (!NavigationGqlHelper::isSchemaAwareOf($requiredContexts) && !NavigationGqlHelper::canSchema('navigationMenus.all') && !NavigationGqlHelper::canSchema('navigationNavs.all')) {
                continue;
            }

            $navs[] = $nav;
        }

        // Load those menus' elements in one query rather than one per menu.
        $menus = $navs ? Menu::find()->id(array_column($navs, 'id'))->status(null)->indexBy('id')->all() : [];

        foreach ($navs as $nav) {
            $menu = $menus[$nav->id] ?? null;

            if (!$menu) {
                continue;
            }

            $type = static::generateType($menu);
            $gqlTypes[$type->name] = $type;
        }

        return $gqlTypes;
    }

    public static function generateType(mixed $context): mixed
    {
        $typeName = Menu::gqlTypeNameByContext($context);

        if ($createdType = GqlEntityRegistry::getEntity($typeName)) {
            return $createdType;
        }

        $contentFieldGqlTypes = self::getContentFields($context);
        $menuFields = Craft::$app->getGql()->prepareFieldDefinitions(array_merge(Element::getFieldDefinitions(), $contentFieldGqlTypes), $typeName);

        return GqlEntityRegistry::createEntity($typeName, new MenuType([
            'name' => $typeName,
            'fields' => function() use ($menuFields) {
                return array_merge([
                    'handle' => [
                        'name' => 'handle',
                        'type' => Type::string(),
                        'description' => 'The menu handle.',
                    ],
                    'title' => [
                        'name' => 'title',
                        'type' => Type::string(),
                        'description' => 'The menu name.',
                    ],
                ], $menuFields);
            },
        ]));
    }
}
