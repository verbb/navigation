<?php
namespace verbb\navigation\integrations;

use verbb\navigation\Navigation;
use verbb\navigation\base\ElementNodeType;
use verbb\navigation\elements\Node;
use verbb\navigation\helpers\NodeTypeHelper;

use Craft;
use craft\db\Query;
use craft\helpers\Json;

use Cake\Utility\Hash;
use craft\feedme\base\Element;
use craft\feedme\events\FeedProcessEvent;
use craft\feedme\Plugin;
use craft\feedme\services\Process;

use yii\base\Event;
use yii\db\Expression;

class NodeFeedMeElement extends Element
{
    // Properties
    // =========================================================================

    public static string $name = 'Navigation Node';
    public static string $class = Node::class;
    public $element = null;


    // Public Methods
    // =========================================================================

    public function getGroupsTemplate(): string
    {
        return 'navigation/_integrations/feed-me/groups';
    }

    public function getColumnTemplate(): string
    {
        return 'navigation/_integrations/feed-me/column';
    }

    public function getMappingTemplate(): string
    {
        return 'navigation/_integrations/feed-me/map';
    }

    public function init(): void
    {
        parent::init();

        Event::on(Process::class, Process::EVENT_STEP_BEFORE_ELEMENT_SAVE, function(FeedProcessEvent $event): void {
            if ($event->feed['elementType'] !== Node::class) {
                return;
            }

            $path = Hash::get($event->feed, 'fieldMapping.children.node');
            $children = $path ? Hash::get(Hash::expand($event->feedData, '/'), $path, []) : [];

            // Feed Me compares parent content before invoking after-save hooks.
            // Include mapped children so an unchanged parent cannot skip their import.
            if ($children) {
                $event->contentData['children'] = $children;
            }
        });

        Event::on(Process::class, Process::EVENT_STEP_AFTER_ELEMENT_SAVE, function(FeedProcessEvent $event): void {
            if ($event->feed['elementType'] === Node::class) {
                $this->_processNestedNode($event);
            }
        });
    }

    public function getGroups(): array
    {
        return Navigation::$plugin->getMenus()->getAllMenus();
    }

    public function getQuery($settings, array $params = []): mixed
    {
        $query = Node::find()
            ->status(null)
            ->menuId($settings['elementGroup'][Node::class])
            ->siteId(Hash::get($settings, 'siteId') ?: Craft::$app->getSites()->getPrimarySite()->id);

        Craft::configure($query, $params);

        return $query;
    }

    public function setModel($settings): \craft\base\Element
    {
        $this->element = new Node();
        $this->element->menuId = $settings['elementGroup'][Node::class];

        $siteId = Hash::get($settings, 'siteId');

        if ($siteId) {
            $this->element->siteId = $siteId;
        }

        return $this->element;
    }


    // Protected Methods
    // =========================================================================

    protected function parseParentId($feedData, $fieldInfo): ?int
    {
        $value = $this->fetchSimpleValue($feedData, $fieldInfo);

        // In Craft 4, we need to explicitly call `setParentId()`, as it's no longer a property
        // only available as a setter method.
        $this->element->setParentId($value);

        return $value;
    }

    protected function parseElementId($feedData, $fieldInfo): ?int
    {
        $value = $this->fetchSimpleValue($feedData, $fieldInfo);
        $match = Hash::get($fieldInfo, 'options.match');

        // Element lookups must have a value to match against
        if ($value === null || $value === '') {
            return null;
        }

        $elementId = null;

        $query = (new Query())
            ->select(['elements.id', 'elements_sites.elementId', 'elements_sites.title', 'elements_sites.slug', 'elements_sites.uri', 'elements_sites.content'])
            ->from(['{{%elements}} elements'])
            ->innerJoin('{{%elements_sites}} elements_sites', '[[elements_sites.elementId]] = [[elements.id]]')
            ->andWhere(['dateDeleted' => null])
            // Nodes link canonical elements, never another element's draft or revision.
            ->andWhere(['elements.draftId' => null, 'elements.revisionId' => null]);

        // A title or slug can be shared across element types, so match the type this node links to.
        $elementType = $this->_linkedElementType($feedData);

        if ($elementType) {
            $query->andWhere(['elements.type' => $elementType]);
        }

        // IDs are element attributes, not keys in Craft's custom-field content.
        if (in_array($match, ['id', 'title', 'slug', 'uri'], true)) {
            $column = $match === 'id' ? 'elements.id' : 'elements_sites.' . $match;
            $query->andWhere(['=', $column, $value]);
        } else {
            // Craft 5 stores content by field-layout element UID. Use each
            // matching field instance's SQL so repeated layouts and scalar
            // field types resolve the same values that Craft reads.
            $globalField = Craft::$app->getFields()->getFieldByHandle((string)$match);

            if (!$globalField) {
                return null;
            }

            $conditions = ['or'];

            foreach (Craft::$app->getFields()->getAllLayouts() as $layout) {
                foreach ($layout->getCustomFields() as $field) {
                    // Feed Me lists global handles; layouts can override them.
                    if ($field->uid === $globalField->uid && ($valueSql = $field->getValueSql()) !== null) {
                        $conditions[] = ['=', new Expression($valueSql), $value];
                    }
                }
            }

            if (count($conditions) === 1) {
                return null;
            }

            $query->andWhere($conditions);
        }

        $result = $query->one();

        if ($result) {
            $elementId = $result['id'];
        }

        if ($elementId) {
            return $elementId;
        }

        return null;
    }

    protected function parseLinkedElementSiteId($feedData, $fieldInfo): ?int
    {
        $value = $this->fetchSimpleValue($feedData, $fieldInfo);

        if ($value === null || $value === '') {
            return null;
        }

        $siteId = (int)$value;
        $this->element->setLinkedElementSiteId($siteId);

        return $siteId;
    }


    // Private Methods
    // =========================================================================

    /**
     * Feed Me parses every attribute before it sets any, so the node's type comes from the feed item's own
     * mapping. Without a mapped type, an existing node keeps its type. When neither names an element node
     * type, matching stays open to any element type, as it was before.
     */
    private function _linkedElementType($feedData): ?string
    {
        $typeInfo = Hash::get($this->feed->fieldMapping ?? [], 'type');
        $type = $typeInfo ? $this->fetchSimpleValue($feedData, $typeInfo) : null;
        $type = NodeTypeHelper::resolveTypeClass(is_string($type) && $type !== '' ? $type : $this->element?->type);

        if (!$type || !is_subclass_of($type, ElementNodeType::class)) {
            return null;
        }

        return $type::getElementType();
    }

    private function _processNestedNode($event): void
    {
        // Save the imported node as the parent, we'll need it in a sec
        $parentId = $event->element->id;

        // Check if we're mapping a node to start looking for children.
        $childrenNode = Hash::get($event->feed, 'fieldMapping.children.node');

        if (!$childrenNode) {
            return;
        }

        // Check if there's any children data for the node we've just imported
        $expandedData = Hash::expand($event->feedData, '/');
        $childrenData = Hash::get($expandedData, $childrenNode, []);

        foreach ($childrenData as $childData) {
            // Prep the data, cutting the nested content to the top of the array
            $newFeedData = Hash::flatten($childData, '/');

            $processedElementIds = [];

            // Directly modify the field mapping data, because we're programatically adding
            // the `parentId`, which cannot be mapped.
            $event->feed['fieldMapping']['parentId'] = [
                'attribute' => true,
                'default' => $parentId,
            ];

            // Trigger the import for each child
            Plugin::$plugin->getProcess()->processFeed(-1, $event->feed, $processedElementIds, $newFeedData);
        }
    }
}
