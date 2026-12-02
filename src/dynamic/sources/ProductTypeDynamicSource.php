<?php
namespace verbb\navigation\dynamic\sources;

use verbb\navigation\Navigation;
use verbb\navigation\base\DynamicSource;
use verbb\navigation\elements\Node;
use verbb\navigation\helpers\DynamicSourceTypes;
use verbb\navigation\helpers\NodeTypeSchemaFields;
use verbb\navigation\helpers\ProductTypeSettings;
use verbb\navigation\models\ProjectedNode;

use Craft;
use craft\base\ElementInterface;
use craft\elements\User;
use craft\commerce\elements\Product as ProductElement;

use DateTime;

class ProductTypeDynamicSource extends DynamicSource
{
    // Static Methods
    // =========================================================================

    public static function canAuthorNode(Node $node, User $user): bool
    {
        if (!(int)($node->data['productTypeId'] ?? 0)) {
            return true;
        }

        $source = ProductTypeSettings::getProductTypeFromNode($node);

        return $source !== null && ProductTypeSettings::canViewProductType($user, $source);
    }

    public static function handle(): string
    {
        return 'productType';
    }

    public static function elementType(): string
    {
        return ProductElement::class;
    }

    public static function getAddNodeSchema(array $context): array
    {
        return [
            NodeTypeSchemaFields::productTypeIdField(),
        ];
    }

    public static function getAddNodeDefaultData(): array
    {
        return ['productTypeId' => ''];
    }

    public static function renderSlideoutHtml(Node $node): string
    {
        return ProductTypeSettings::renderSlideoutHtml($node);
    }

    public static function applyPostData(Node $node): void
    {
        ProductTypeSettings::applyPostData($node);
    }

    public static function validateNode(Node $node): bool
    {
        if (!ProductTypeSettings::getProductTypeFromNode($node)) {
            $node->addError('data', Craft::t('navigation', 'Please select a product type.'));

            return false;
        }

        return true;
    }

    public static function getDefaultTitle(Node $node): ?string
    {
        return ProductTypeSettings::getProductTypeFromNode($node)?->name;
    }

    public static function getTypeLabel(Node $node): ?string
    {
        return ProductTypeSettings::getProductTypeFromNode($node)?->name;
    }

    public static function canCacheProjections(Node $node): bool
    {
        // A condition rule can depend on the current user or a relative date, which a shared cache can't follow.
        return empty($node->data['productCondition']);
    }

    public static function getProjectedChildren(Node $parent, int $siteId): array
    {
        $settings = is_array($parent->data) ? $parent->data : [];
        $productTypeId = (int)($settings['productTypeId'] ?? 0);

        if (!$productTypeId) {
            return [];
        }

        // Live products only for public projections.
        $query = ProductElement::find()
            ->typeId($productTypeId)
            ->siteId($siteId);
        Navigation::$plugin->getDynamicSources()->applyProjectionStatus($query);

        ProductTypeSettings::applyToQuery($query, $parent);

        return array_map(
            static fn(ProductElement $product): ProjectedNode => ProjectedNode::fromElement($product, $parent),
            $query->all(),
        );
    }

    public static function getNextProjectionChangeDate(Node $node, int $siteId): ?DateTime
    {
        $productTypeId = (int)($node->data['productTypeId'] ?? 0);

        if (!$productTypeId) {
            return null;
        }

        // A pending product goes live at its post date, and a live one leaves at its expiry date, without a save.
        // Unlike entries, products don't report their expiry dates to Craft's cache collection.
        $nextPost = ProductElement::find()
            ->typeId($productTypeId)
            ->siteId($siteId)
            ->status(ProductElement::STATUS_PENDING)
            ->orderBy(['commerce_products.postDate' => SORT_ASC])
            ->one()
            ?->postDate;

        $nextExpiry = ProductElement::find()
            ->typeId($productTypeId)
            ->siteId($siteId)
            ->andWhere(['not', ['commerce_products.expiryDate' => null]])
            ->orderBy(['commerce_products.expiryDate' => SORT_ASC])
            ->one()
            ?->expiryDate;

        $dates = array_filter([$nextPost, $nextExpiry]);

        return $dates ? min($dates) : null;
    }

    public static function getCacheTags(Node $node): array
    {
        $productType = ProductTypeSettings::getProductTypeFromNode($node);

        if (!$productType?->uid) {
            return [];
        }

        return [Navigation::$plugin->getNavigationCache()->productTypeTag($productType->uid)];
    }

    public static function getCacheTagsForProjectedElement(ElementInterface $element): array
    {
        if (!$element instanceof ProductElement) {
            return [];
        }

        $type = \craft\commerce\Plugin::getInstance()->getProductTypes()->getProductTypeById((int)$element->typeId);

        if (!$type?->uid) {
            return [];
        }

        return [Navigation::$plugin->getNavigationCache()->productTypeTag($type->uid)];
    }

    public static function shouldDeleteNodeOnSourceDelete(Node $node, string $sourceType, int $sourceId): bool
    {
        return $sourceType === DynamicSourceTypes::PRODUCT_TYPE
            && (int)($node->data['productTypeId'] ?? 0) === $sourceId;
    }
}
