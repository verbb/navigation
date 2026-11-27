<?php
namespace verbb\navigation\fields;

use verbb\navigation\Navigation;
use verbb\navigation\gql\arguments\NodeArguments;
use verbb\navigation\gql\interfaces\NodeInterface;
use verbb\navigation\gql\resolvers\NodeResolver;

use Craft;
use craft\base\ElementInterface;
use craft\base\Field;
use craft\helpers\Html;

use yii\db\Schema;

use GraphQL\Type\Definition\Type;

class NavigationField extends Field
{
    // Static Methods
    // =========================================================================

    public static function displayName(): string
    {
        return Craft::t('navigation', 'Navigation');
    }

    public static function icon(): string
    {
        return '@verbb/navigation/icon-mask.svg';
    }

    public static function defaultSelectionLabel(): string
    {
        return Craft::t('navigation', 'Select a menu');
    }

    public static function dbType(): array|string
    {
        return Schema::TYPE_TEXT;
    }


    // Public Methods
    // =========================================================================

    public function getSettingsHtml(): ?string
    {
        return Craft::$app->getView()->renderTemplate('navigation/_field/settings', [

        ]);
    }

    public function normalizeValue(mixed $value, ?ElementInterface $element): mixed
    {
        // The value is a menu handle. Templates pass it to node queries as criteria, so
        // nothing else may reach them. An array stored before this was enforced is read
        // as the handle it holds, so the entry still shows that menu, or as empty otherwise.
        if (is_array($value)) {
            $value = $value['handle'] ?? null;
        }

        return is_string($value) ? $value : null;
    }

    public function normalizeValueFromRequest(mixed $value, ?ElementInterface $element): mixed
    {
        // Keep an invalid submission until validation reports it. Saves that skip
        // validation still store only a handle, because serializeValue() normalizes it.
        if ($value !== null && !is_string($value)) {
            return $value;
        }

        return $this->normalizeValue($value, $element);
    }

    public function serializeValue(mixed $value, ?ElementInterface $element): mixed
    {
        return $this->normalizeValue($value, $element);
    }

    public function getElementValidationRules(): array
    {
        return [
            ['string'],
        ];
    }

    public function getContentGqlType(): Type|array
    {
        return [
            'name' => $this->handle,
            'type' => Type::listOf(NodeInterface::getType()),
            'args' => NodeArguments::getArguments(),
            'resolve' => NodeResolver::class . '::resolve',
        ];
    }


    // Protected Methods
    // =========================================================================

    protected function inputHtml(mixed $value, ?ElementInterface $element, bool $inline): string
    {
        $navs = Navigation::$plugin->getMenus()->getAllMenus();

        $options = [
            '' => Craft::t('navigation', 'Select a menu'),
        ];

        foreach ($navs as $nav) {
            $options[$nav->handle] = $nav->name;
        }

        $id = Html::id($this->handle);

        return Craft::$app->getView()->renderTemplate('navigation/_field/input', [
            'id' => $id,
            'name' => $this->handle,
            // A rejected submission is kept for validation, but the select can only show a handle.
            'value' => is_string($value) ? $value : null,
            'options' => $options,
        ]);
    }

    protected function optionsSettingLabel(): string
    {
        return Craft::t('navigation', 'Navigation Options');
    }
}
