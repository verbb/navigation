<?php
namespace verbb\navigation\base;

use verbb\navigation\elements\Node;

use craft\base\ElementInterface;
use craft\elements\User;

use DateTime;

abstract class DynamicSource implements DynamicSourceProvider
{
    // Static Methods
    // =========================================================================

    /** Extensions can restrict source selection without changing the provider interface. */
    public static function canAuthorNode(Node $node, User $user): bool
    {
        return true;
    }

    /**
     * Whether Navigation may cache this node's projected children between requests. Return true only
     * when the children depend on nothing but the node's settings and the source's content, because a
     * cached projection is shared by every visitor on the site. Saving content in the source clears it.
     */
    public static function canCacheProjections(Node $node): bool
    {
        return false;
    }

    /**
     * When a cached projection can change without a save, such as a pending entry's post date.
     * Expiry dates of the projected elements themselves are handled already.
     */
    public static function getNextProjectionChangeDate(Node $node, int $siteId): ?DateTime
    {
        return null;
    }

    public static function displayName(): string
    {
        /** @var class-string<ElementInterface> $elementType */
        $elementType = static::elementType();

        return $elementType::pluralDisplayName();
    }
}
