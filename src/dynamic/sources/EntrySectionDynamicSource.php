<?php
namespace verbb\navigation\dynamic\sources;

use verbb\navigation\base\DynamicSource;
use verbb\navigation\elements\Node;
use verbb\navigation\helpers\DynamicSourceTypes;
use verbb\navigation\helpers\EntrySectionSettings;
use verbb\navigation\helpers\NodeTypeSchemaFields;
use verbb\navigation\models\ProjectedNode;
use verbb\navigation\Navigation;

use Craft;
use craft\base\ElementInterface;
use craft\elements\Entry as EntryElement;
use craft\elements\User;
use craft\models\Section;

use DateTime;

class EntrySectionDynamicSource extends DynamicSource
{
    // Static Methods
    // =========================================================================

    public static function canAuthorNode(Node $node, User $user): bool
    {
        if (!(int)($node->data['sectionId'] ?? 0)) {
            return true;
        }

        $source = EntrySectionSettings::getSectionFromNode($node);

        return $source !== null && $user->can('viewEntries:' . $source->uid);
    }

    public static function handle(): string
    {
        return 'entrySection';
    }

    public static function elementType(): string
    {
        return EntryElement::class;
    }

    public static function getAddNodeSchema(array $context): array
    {
        return [
            NodeTypeSchemaFields::sectionIdField(),
        ];
    }

    public static function getAddNodeDefaultData(): array
    {
        return ['sectionId' => ''];
    }

    public static function renderSlideoutHtml(Node $node): string
    {
        return EntrySectionSettings::renderSlideoutHtml($node);
    }

    public static function applyPostData(Node $node): void
    {
        EntrySectionSettings::applyPostData($node);
    }

    public static function validateNode(Node $node): bool
    {
        if (!EntrySectionSettings::getSectionFromNode($node)) {
            $node->addError('data', Craft::t('navigation', 'Please select a section.'));

            return false;
        }

        return true;
    }

    public static function getDefaultTitle(Node $node): ?string
    {
        return EntrySectionSettings::getSectionFromNode($node)?->name;
    }

    public static function getTypeLabel(Node $node): ?string
    {
        return EntrySectionSettings::getSectionFromNode($node)?->name;
    }

    public static function canCacheProjections(Node $node): bool
    {
        // A condition rule can depend on the current user or a relative date, which a shared cache can't follow.
        return empty($node->data['entryCondition']);
    }

    public static function getProjectedChildren(Node $parent, int $siteId): array
    {
        $settings = is_array($parent->data) ? $parent->data : [];
        $sectionId = (int)($settings['sectionId'] ?? 0);

        if (!$sectionId) {
            return [];
        }

        $parentEntryId = (int)($settings['parentEntryId'] ?? 0) ?: null;
        $section = Craft::$app->getEntries()->getSectionById($sectionId);

        // Default to Craft live statuses so public projections never leak disabled /
        // unpublished entries. Preview uses DynamicSources::includePendingProjections.
        $query = EntryElement::find()
            ->sectionId($sectionId)
            ->siteId($siteId);
        Navigation::$plugin->getDynamicSources()->applyProjectionStatus($query);

        if ($parentEntryId) {
            $query->descendantOf($parentEntryId)->level(max(1, (int)$parent->level) + 1);
        } elseif ($section?->type === Section::TYPE_STRUCTURE) {
            $query->level(1);
        }

        EntrySectionSettings::applyToQuery($query, $parent);

        return array_map(
            static fn(EntryElement $entry): ProjectedNode => ProjectedNode::fromElement($entry, $parent),
            $query->all(),
        );
    }

    public static function getNextProjectionChangeDate(Node $node, int $siteId): ?DateTime
    {
        $sectionId = (int)($node->data['sectionId'] ?? 0);

        if (!$sectionId) {
            return null;
        }

        // A pending entry goes live at its post date without a save.
        return EntryElement::find()
            ->sectionId($sectionId)
            ->siteId($siteId)
            ->status(EntryElement::STATUS_PENDING)
            ->orderBy(['entries.postDate' => SORT_ASC])
            ->one()
            ?->postDate;
    }

    public static function getCacheTags(Node $node): array
    {
        $section = EntrySectionSettings::getSectionFromNode($node);

        if (!$section?->uid) {
            return [];
        }

        return [Navigation::$plugin->getNavigationCache()->sectionTag($section->uid)];
    }

    public static function getCacheTagsForProjectedElement(ElementInterface $element): array
    {
        if (!$element instanceof EntryElement) {
            return [];
        }

        $section = $element->getSection();

        if (!$section?->uid) {
            return [];
        }

        return [Navigation::$plugin->getNavigationCache()->sectionTag($section->uid)];
    }

    public static function shouldDeleteNodeOnSourceDelete(Node $node, string $sourceType, int $sourceId): bool
    {
        return $sourceType === DynamicSourceTypes::SECTION
            && (int)($node->data['sectionId'] ?? 0) === $sourceId;
    }
}
