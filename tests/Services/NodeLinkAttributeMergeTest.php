<?php

use Tests\Support\Fixtures\NavigationFixtureFactory as F;
use Twig\Markup;

function linkAttributeMergeNode(): verbb\navigation\elements\Node
{
    $menu = F::menu();
    $node = F::customNode($menu, 'External', 'https://example.com/page');
    $node->newWindow = true;
    $node->classes = 'menu-item';
    $node->customAttributes = [
        ['attribute' => 'data-track', 'value' => 'menu'],
        ['attribute' => 'tabindex', 'value' => '2'],
    ];

    expect(Craft::$app->getElements()->saveElement($node))->toBeTrue();

    return $node;
}

it('adds a passed rel to a new window node without losing noopener', function() {
    $node = linkAttributeMergeNode();
    $html = (string)$node->getLink(['rel' => 'nofollow']);

    expect($html)->toContain('rel="noopener nofollow"');
    expect($html)->not->toContain('[');

    expect((string)$node->getLink(['rel' => ['nofollow', 'sponsored']]))->toContain('rel="noopener nofollow sponsored"');
});

it('replaces the node value with a passed target, href or custom attribute', function() {
    $node = linkAttributeMergeNode();
    $html = (string)$node->getLink([
        'target' => '_self',
        'href' => '/other',
        'data-track' => 'footer',
        'tabindex' => 0,
    ]);

    expect($html)->toContain('target="_self"', 'href="/other"', 'data-track="footer"', 'tabindex="0"');
    expect($html)->not->toContain('[');
    expect($html)->not->toContain('_blank');
    expect($html)->not->toContain('example.com');
    expect($html)->not->toContain('"menu"');
    expect($html)->not->toContain('tabindex="2"');

    $attributes = (string)$node->getLinkAttributes(['target' => '_self']);
    expect($attributes)->toContain('target="_self"');
    expect($attributes)->not->toContain('[');
});

it('still adds passed classes to the node classes', function() {
    $node = linkAttributeMergeNode();

    expect((string)$node->getLink(['class' => 'nav-link']))->toContain('class="menu-item nav-link"');
    expect((string)$node->getLink(['class' => ['nav-link', 'is-big']]))->toContain('class="menu-item nav-link is-big"');
    expect((string)$node->getLink(['class' => 'menu-item']))->toContain('class="menu-item"');

    // A Twig capture block passes Markup rather than a string.
    expect((string)$node->getLink(['class' => new Markup('nav-link', 'UTF-8')]))->toContain('class="menu-item nav-link"');
});

it('keeps passed attributes the node does not have', function() {
    $menu = F::menu();
    $node = F::customNode($menu, 'Plain', '/plain');

    $html = (string)$node->getLink([
        'rel' => ['nofollow', 'sponsored'],
        'class' => ['a', 'b'],
        'aria-current' => 'page',
    ]);

    expect($html)->toContain('rel="nofollow sponsored"', 'class="a b"', 'aria-current="page"');
    expect($html)->not->toContain('target=');
    expect($html)->not->toContain('[');
});

it('never lets a custom rel open the link with access to the original tab', function(string $attribute, string $rel, string $expected) {
    $node = linkAttributeMergeNode();
    $node->customAttributes = [['attribute' => $attribute, 'value' => $rel]];

    $html = (string)$node->getLink();

    expect($html)->toContain($expected)
        ->and($html)->not->toMatch('/(?<!no)opener/i')
        ->and($node->getCustomLinkAttributes())->not->toContain($rel);
})->with([
    'on its own' => ['rel', 'opener', 'rel="noopener"'],
    'any case' => ['rel', 'OPENER', 'rel="noopener"'],
    'with other values' => ['rel', "nofollow  opener\tsponsored", 'rel="nofollow sponsored"'],
    'from a template' => ['rel', "{{ 'open' ~ 'er' }} nofollow", 'rel="nofollow"'],
]);

it('keeps other custom rel values as entered', function() {
    $node = linkAttributeMergeNode();
    $node->customAttributes = [['attribute' => 'rel', 'value' => 'nofollow noreferrer']];

    expect($node->getCustomLinkAttributes())->toBe(['rel' => 'nofollow noreferrer'])
        ->and((string)$node->getLink())->toContain('rel="nofollow noreferrer"');
});
