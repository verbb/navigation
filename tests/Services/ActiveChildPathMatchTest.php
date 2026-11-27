<?php

use Tests\Support\Fixtures\NavigationFixtureFactory as F;
use Tests\Support\WebRequestSimulator as W;
use verbb\navigation\elements\Node;
use verbb\navigation\models\ProjectedNode;

/**
 * hasActiveChild means a descendant nav node is current. A child that is only
 * active through its own path section must not make its parent active, with or
 * without projected children.
 */
function activeChildPathMatchUrl(string $path): string
{
    return rtrim(Craft::$app->getSites()->getPrimarySite()->getBaseUrl(), '/') . $path;
}

function activeChildPathMatchFlags(array $nodes): array
{
    $flags = [];

    foreach ($nodes as $node) {
        $key = $node instanceof ProjectedNode ? 'projected:' . $node->elementId : $node->title;
        $flags[$key] = [$node->getCurrent(), $node->getActive(), $node->hasActiveChild()];
    }

    return $flags;
}

it('does not mark a parent active when a stored child only matches by path', function() {
    $menu = F::menu();
    $parent = F::passiveNode($menu, 'Resources');
    F::customNode($menu, 'Pages', '/active-child-path/pages', $parent);

    foreach ([null, false] as $projected) {
        W::withAbsoluteUrl(activeChildPathMatchUrl('/active-child-path/pages/about'), function() use ($menu, $projected) {
            $query = Node::find()->menuId($menu->id);

            if ($projected !== null) {
                $query->withProjectedChildren($projected);
            }

            $flags = activeChildPathMatchFlags($query->all());

            expect($flags['Pages'])->toBe([false, true, false]);
            expect($flags['Resources'])->toBe([false, false, false]);
        });
    }
});

it('still marks a parent active when a stored child is current', function() {
    $menu = F::menu();
    $parent = F::passiveNode($menu, 'Resources');
    F::customNode($menu, 'Pages', '/active-child-path/pages', $parent);

    W::withAbsoluteUrl(activeChildPathMatchUrl('/active-child-path/pages'), function() use ($menu) {
        $flags = activeChildPathMatchFlags(Node::find()->menuId($menu->id)->all());

        expect($flags['Pages'])->toBe([true, true, false]);
        expect($flags['Resources'])->toBe([false, true, true]);
    });
});

it('does not mark a parent active when a deeper stored child only matches by path', function() {
    $menu = F::menu();
    $root = F::passiveNode($menu, 'Root');
    $group = F::passiveNode($menu, 'Group', $root);
    F::customNode($menu, 'Pages', '/active-child-path/pages', $group);

    W::withAbsoluteUrl(activeChildPathMatchUrl('/active-child-path/pages/about'), function() use ($menu) {
        $flags = activeChildPathMatchFlags(Node::find()->menuId($menu->id)->all());

        expect($flags['Group'])->toBe([false, false, false]);
        expect($flags['Root'])->toBe([false, false, false]);
    });
});

it('does not mark a dynamic node active when a projected child only matches by path', function() {
    $menu = F::menu();
    $section = F::entrySection();
    $entries = F::entries(2, $section);
    F::dynamicSectionNode($menu, $section);

    W::withAbsoluteUrl(activeChildPathMatchUrl('/' . $entries[0]->uri . '/comments'), function() use ($menu, $section, $entries) {
        $flags = activeChildPathMatchFlags(Node::find()->menuId($menu->id)->all());

        expect($flags['projected:' . $entries[0]->id])->toBe([false, true, false]);
        expect($flags[$section->name])->toBe([false, false, false]);
    });

    W::withAbsoluteUrl(activeChildPathMatchUrl('/' . $entries[0]->uri), function() use ($menu, $section, $entries) {
        $flags = activeChildPathMatchFlags(Node::find()->menuId($menu->id)->all());

        expect($flags['projected:' . $entries[0]->id])->toBe([true, true, false]);
        expect($flags[$section->name])->toBe([false, true, true]);
    });
});
