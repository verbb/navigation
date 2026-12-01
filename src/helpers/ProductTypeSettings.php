<?php
namespace verbb\navigation\helpers;

use verbb\navigation\elements\Node;

use Craft;
use craft\commerce\elements\conditions\products\ProductCondition;
use craft\commerce\elements\Product as ProductElement;
use craft\commerce\models\ProductType;
use craft\commerce\Plugin as Commerce;
use craft\elements\db\ElementQuery;
use craft\elements\User;
use craft\helpers\Component;
use craft\helpers\Cp;
use craft\helpers\Html;

class ProductTypeSettings
{
    // Static Methods
    // =========================================================================

    public static function productTypeOptions(): array
    {
        $options = [[
            'label' => Craft::t('navigation', 'Select a product type'),
            'value' => '',
        ]];

        foreach (self::_getViewableProductTypes(Commerce::getInstance()->getProductTypes()) as $productType) {
            $options[] = [
                'label' => $productType->name,
                'value' => (string)$productType->id,
            ];
        }

        return $options;
    }

    public static function orderByOptions(): array
    {
        return [
            ['label' => Craft::t('navigation', 'Default'), 'value' => self::ORDER_DEFAULT],
            ['label' => Craft::t('navigation', 'Title (ascending)'), 'value' => self::ORDER_TITLE_ASC],
            ['label' => Craft::t('navigation', 'Title (descending)'), 'value' => self::ORDER_TITLE_DESC],
            ['label' => Craft::t('navigation', 'Date created (newest first)'), 'value' => self::ORDER_DATE_CREATED_DESC],
            ['label' => Craft::t('navigation', 'Date created (oldest first)'), 'value' => self::ORDER_DATE_CREATED_ASC],
        ];
    }

    public static function getProductTypeFromNode(Node $node): ?ProductType
    {
        $productTypeId = (int)($node->data['productTypeId'] ?? 0);

        if (!$productTypeId) {
            return null;
        }

        return Commerce::getInstance()->getProductTypes()->getProductTypeById($productTypeId);
    }

    public static function canViewProductType(User $user, ProductType $productType): bool
    {
        return self::_canViewProductType(Commerce::getInstance()->getProductTypes(), $user, $productType);
    }

    public static function getProductCondition(Node $node): ProductCondition
    {
        $productType = self::getProductTypeFromNode($node);

        if (!empty($node->data['productCondition'])) {
            $condition = Craft::$app->getConditions()->createCondition(array_merge(
                $node->data['productCondition'],
                ['class' => ProductCondition::class, 'elementType' => ProductElement::class],
            ));
        } else {
            $condition = ProductElement::createCondition();
        }

        if ($productType) {
            $condition->sourceKey = 'productType:' . $productType->uid;
        }

        return $condition;
    }

    public static function renderBasicFieldsHtml(Node $node): string
    {
        $html = Cp::selectFieldHtml([
            'label' => Craft::t('commerce', 'Product Type'),
            'instructions' => Craft::t('navigation', 'Choose a product type. Its products will appear as children when the menu is rendered.'),
            'id' => 'productTypeId',
            'name' => 'productTypeId',
            'value' => $node->data['productTypeId'] ?? '',
            'options' => self::productTypeOptions(),
            'required' => true,
        ]);

        $html .= Cp::selectFieldHtml([
            'label' => Craft::t('navigation', 'Sort Order'),
            'instructions' => Craft::t('navigation', 'How projected products should be ordered under this node.'),
            'id' => 'orderBy',
            'name' => 'orderBy',
            'value' => $node->data['orderBy'] ?? self::ORDER_DEFAULT,
            'options' => self::orderByOptions(),
        ]);

        $html .= DynamicProjectionSettings::limitFieldHtml($node);

        return $html;
    }

    public static function renderProductConditionHtml(Node $node): string
    {
        if (!self::getProductTypeFromNode($node)) {
            return Html::tag('p', Craft::t('navigation', 'Select a product type first to configure product conditions.'), [
                'class' => ['light'],
            ]);
        }

        $productCondition = self::getProductCondition($node);
        $productCondition->mainTag = 'div';
        $productCondition->id = 'product-condition';
        $productCondition->name = 'productCondition';
        $productCondition->forProjectConfig = true;

        return Cp::fieldHtml($productCondition->getBuilderHtml(), [
            'label' => Craft::t('navigation', 'Product Conditions'),
            'instructions' => Craft::t('navigation', 'Only include products that match the following rules:'),
        ]);
    }

    public static function renderSlideoutHtml(Node $node): string
    {
        $view = Craft::$app->getView();

        return $view->namespaceInputs(
            fn() => self::renderBasicFieldsHtml($node),
            'data',
        ) . self::renderProductConditionHtml($node);
    }

    public static function applyPostData(Node $node): void
    {
        $request = Craft::$app->getRequest();
        $data = is_array($node->data) ? $node->data : [];
        $data['orderBy'] = self::normalizeOrderBy($data['orderBy'] ?? self::ORDER_DEFAULT);

        if ($request instanceof \yii\web\Request && $request->getIsPost() && $request->getBodyParam('productCondition') !== null) {
            $conditionConfig = Component::cleanseConfig($request->getBodyParam('productCondition'));

            if (empty($conditionConfig['conditionRules'])) {
                unset($data['productCondition']);
            } else {
                $condition = Craft::$app->getConditions()->createCondition(array_merge(
                    $conditionConfig,
                    ['class' => ProductCondition::class, 'elementType' => ProductElement::class],
                ));
                $data['productCondition'] = $condition->getConfig();
            }
        }

        $node->data = $data;
    }

    public static function applyToQuery(ElementQuery $query, Node $parent): void
    {
        $settings = is_array($parent->data) ? $parent->data : [];
        $productTypeId = (int)($settings['productTypeId'] ?? 0);
        $siteId = $query->siteId;
        $status = $query->status;

        if (!empty($settings['productCondition'])) {
            $condition = Craft::$app->getConditions()->createCondition(array_merge(
                $settings['productCondition'],
                ['class' => ProductCondition::class, 'elementType' => ProductElement::class],
            ));
            $condition->modifyQuery($query);

            $query->typeId($productTypeId)->siteId($siteId)->status($status);
        }

        self::applyOrderBy($query, $settings);
        DynamicProjectionSettings::applyLimit($query, $settings);
    }

    public static function applyOrderBy(ElementQuery $query, array $settings): void
    {
        $orderBy = self::normalizeOrderBy($settings['orderBy'] ?? self::ORDER_DEFAULT);

        if ($orderBy === self::ORDER_DEFAULT) {
            $query->orderBy(['title' => SORT_ASC]);

            return;
        }

        $query->orderBy(match ($orderBy) {
            self::ORDER_TITLE_DESC => ['title' => SORT_DESC],
            self::ORDER_DATE_CREATED_ASC => ['dateCreated' => SORT_ASC],
            self::ORDER_DATE_CREATED_DESC => ['dateCreated' => SORT_DESC],
            default => ['title' => SORT_ASC],
        });
    }

    public static function normalizeOrderBy(mixed $orderBy): string
    {
        return is_string($orderBy) && in_array($orderBy, [
            self::ORDER_DEFAULT,
            self::ORDER_TITLE_ASC,
            self::ORDER_TITLE_DESC,
            self::ORDER_DATE_CREATED_ASC,
            self::ORDER_DATE_CREATED_DESC,
        ], true) ? $orderBy : self::ORDER_DEFAULT;
    }

    /**
     * Commerce 5.7 added `getViewableProductTypes()` and deprecated `getEditableProductTypes()`, but
     * Commerce 5.6 and earlier (the only releases available on Craft 5.9) have just the editable
     * variant. Prefer the new method so Commerce 5.7+ doesn't log a deprecation warning.
     */
    private static function _getViewableProductTypes(object $productTypes): array
    {
        if (method_exists($productTypes, 'getViewableProductTypes')) {
            return $productTypes->getViewableProductTypes();
        }

        return $productTypes->getEditableProductTypes();
    }

    /**
     * Commerce 5.7 replaced `commerce-editProductType:{uid}` with separate View and Save products
     * permissions and deprecated `hasPermission()`, which still checks the old name there, so only users
     * with a leftover pre-5.7 grant would pass. Check View products on 5.7+, as the Entries source does
     * for entries. `getViewableProductTypes()` arrived in the same release, so it marks 5.7 here too.
     */
    private static function _canViewProductType(object $productTypes, User $user, object $productType): bool
    {
        if (method_exists($productTypes, 'getViewableProductTypes')) {
            return $user->can('commerce-viewProductType:' . $productType->uid);
        }

        return $productTypes->hasPermission($user, $productType, 'commerce-editProductType');
    }


    // Constants
    // =========================================================================

    public const ORDER_DEFAULT = 'default';
    public const ORDER_TITLE_ASC = 'title asc';
    public const ORDER_TITLE_DESC = 'title desc';
    public const ORDER_DATE_CREATED_DESC = 'dateCreated desc';
    public const ORDER_DATE_CREATED_ASC = 'dateCreated asc';
}
