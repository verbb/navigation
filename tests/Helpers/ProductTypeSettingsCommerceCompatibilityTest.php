<?php

use verbb\navigation\helpers\ProductTypeSettings;

use craft\elements\User;

// Commerce isn't installed in the test app, so these stubs stand in for the two shapes of
// Commerce's ProductTypes service: 5.6 and earlier (Craft 5.9) only have getEditableProductTypes(),
// and 5.7+ adds getViewableProductTypes() and deprecates the editable variant. 5.7 also replaces the
// `commerce-editProductType:{uid}` permission with View and Save products, and deprecates hasPermission().

test('product type options fall back to editable product types before Commerce 5.7', function() {
    $productTypes = new class () {
        public function getEditableProductTypes(): array
        {
            return ['editable'];
        }
    };

    $method = new ReflectionMethod(ProductTypeSettings::class, '_getViewableProductTypes');

    expect($method->invoke(null, $productTypes))->toBe(['editable']);
});

test('product type options use viewable product types on Commerce 5.7+ without the deprecated call', function() {
    $productTypes = new class () {
        public function getViewableProductTypes(): array
        {
            return ['viewable'];
        }

        public function getEditableProductTypes(): array
        {
            throw new RuntimeException('The deprecated getEditableProductTypes() was called.');
        }
    };

    $method = new ReflectionMethod(ProductTypeSettings::class, '_getViewableProductTypes');

    expect($method->invoke(null, $productTypes))->toBe(['viewable']);
});

test('Products Dynamic authoring checks the edit permission through hasPermission() before Commerce 5.7', function() {
    $productTypes = new class () {
        public array $calls = [];

        public function getEditableProductTypes(): array
        {
            return [];
        }

        public function hasPermission(User $user, object $productType, ?string $checkPermissionName = null): bool
        {
            $this->calls[] = [$user->username, $productType->uid, $checkPermissionName];

            return $user->username === 'editor';
        }
    };
    $productType = (object)['uid' => 'product-type-uid'];
    $method = new ReflectionMethod(ProductTypeSettings::class, '_canViewProductType');

    expect($method->invoke(null, $productTypes, new User(['username' => 'editor']), $productType))->toBeTrue()
        ->and($method->invoke(null, $productTypes, new User(['username' => 'author']), $productType))->toBeFalse()
        ->and($productTypes->calls)->toBe([
            ['editor', 'product-type-uid', 'commerce-editProductType'],
            ['author', 'product-type-uid', 'commerce-editProductType'],
        ]);
});

test('Products Dynamic authoring checks View products on Commerce 5.7+ without the deprecated hasPermission()', function() {
    $productTypes = new class () {
        public function getViewableProductTypes(): array
        {
            return [];
        }

        public function hasPermission(): bool
        {
            throw new RuntimeException('The deprecated hasPermission() was called.');
        }
    };
    $productType = (object)['uid' => 'product-type-uid'];
    $method = new ReflectionMethod(ProductTypeSettings::class, '_canViewProductType');

    $viewer = new class () extends User {
        public array $checked = [];

        public function can(string $permission): bool
        {
            $this->checked[] = $permission;

            return $permission === 'commerce-viewProductType:product-type-uid';
        }
    };
    $other = new class () extends User {
        public function can(string $permission): bool
        {
            return false;
        }
    };

    expect($method->invoke(null, $productTypes, $viewer, $productType))->toBeTrue()
        ->and($viewer->checked)->toBe(['commerce-viewProductType:product-type-uid'])
        ->and($method->invoke(null, $productTypes, $other, $productType))->toBeFalse();
});
