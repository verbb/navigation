<?php

declare(strict_types=1);

use craft\elements\Entry;
use craft\elements\User;
use craft\mcp\capabilities\Elements;
use craft\mcp\elements\ElementAdapterRegistry;
use Mcp\Exception\ToolCallException;
use Tests\Support\Fixtures\NavigationFixtureFactory as F;
use verbb\navigation\elements\Node;
use verbb\navigation\nodetypes\Entry as EntryNodeType;
use verbb\navigation\nodetypes\Site as SiteNodeType;

uses()->group('mcp');

beforeEach(function() {
    $this->identity = Craft::$app->getUser()->getIdentity();

    if (!class_exists(ElementAdapterRegistry::class)) {
        $this->markTestSkipped('Craft’s MCP server needs Craft 5.12 or later.');
    }

    Craft::$app->getUser()->setIdentity(User::find()->admin()->one());

    // Craft caches element sources for the request, so each test needs to see the section it creates.
    $this->sources = Craft::$app->getElementSources();
    $this->sourceProperty = new ReflectionProperty(craft\base\Element::class, 'sources');
    $this->nativeSources = $this->sourceProperty->getValue();
    $this->sourceProperty->setValue(null, []);
    Craft::$app->set('elementSources', new craft\services\ElementSources());

    $this->tools = fn(): Elements => Craft::$app->get('mcp')->getCapabilityContainer()->get(Elements::class);
    $this->primaryId = Craft::$app->getSites()->getPrimarySite()->id;
    $this->secondary = F::secondarySite();
    $this->menu = F::menu();

    // An entry that exists only on the secondary site, linked from a primary-site node.
    $section = F::entrySection();
    $section->setSiteSettings([$section->getSiteSettings()[$this->secondary->id]]);
    expect(Craft::$app->getEntries()->saveSection($section))->toBeTrue();

    $this->entry = new Entry([
        'sectionId' => $section->id,
        'typeId' => $section->getEntryTypes()[0]->id,
        'siteId' => $this->secondary->id,
        'title' => 'Secondary-only entry',
        'slug' => 'secondary-only',
        'enabled' => true,
    ]);
    expect(Craft::$app->getElements()->saveElement($this->entry))->toBeTrue(json_encode($this->entry->getErrors()));

    $this->entryNode = fn(array $attributes = []): array => ($this->tools)()->create('navigation-nodes', [
        'menuHandle' => $this->menu->handle,
        'siteId' => $this->primaryId,
        'type' => EntryNodeType::class,
        'linkedElementId' => $this->entry->id,
        'title' => 'Kontakt',
        ...$attributes,
    ]);
});

afterEach(function() {
    Craft::$app->getUser()->setIdentity($this->identity ?? null);

    if (isset($this->sources)) {
        Craft::$app->set('elementSources', $this->sources);
        $this->sourceProperty->setValue(null, $this->nativeSources);
    }
});

it('links a node to an element on another site', function() {
    $created = ($this->entryNode)(['linkedElementSiteId' => $this->secondary->id]);
    $node = Node::find()->id($created['element']['id'])->siteId($this->primaryId)->one();

    expect($created['element']['linkedElementSiteId'])->toBe($this->secondary->id)
        ->and($node->getElementSiteId())->toBe($this->secondary->id)
        ->and($node->getElement()?->id)->toBe($this->entry->id)
        ->and($node->getUrl())->toBe($this->entry->getUrl());

    $fetched = ($this->tools)()->get('navigation-nodes', id: $node->id, siteId: $this->primaryId);

    expect($fetched['element']['linkedElementSiteId'] ?? null)->toBe($this->secondary->id);
});

it('says a linked element was not found on the node’s site rather than unauthorized', function() {
    ($this->entryNode)();
})->throws(ToolCallException::class, 'not found on site');

it('relinks an element on the node’s own site when linkedElementSiteId is null', function() {
    $created = ($this->entryNode)(['linkedElementSiteId' => $this->secondary->id]);

    expect(fn() => ($this->tools)()->update('navigation-nodes', id: $created['element']['id'], siteId: $this->primaryId, attributes: ['linkedElementSiteId' => null]))
        ->toThrow(ToolCallException::class, 'not found on site');

    $node = Node::find()->id($created['element']['id'])->siteId($this->primaryId)->one();

    expect($node->getElementSiteId())->toBe($this->secondary->id);
});

it('rejects a linked element site that does not exist', function() {
    ($this->entryNode)(['linkedElementSiteId' => 999999]);
})->throws(ToolCallException::class, 'Site 999999 not found.');

it('creates a Site node that links to another site', function() {
    $created = ($this->tools)()->create('navigation-nodes', [
        'menuHandle' => $this->menu->handle,
        'siteId' => $this->primaryId,
        'type' => SiteNodeType::class,
        'linkedSiteId' => $this->secondary->id,
        'title' => 'Other site',
    ]);
    $node = Node::find()->id($created['element']['id'])->siteId($this->primaryId)->one();

    expect($node->data['siteId'] ?? null)->toBe($this->secondary->id)
        ->and($node->getUrl())->toBe(rtrim($this->secondary->getBaseUrl(), '/'));
});

it('requires a linked site for a new Site node', function() {
    ($this->tools)()->create('navigation-nodes', [
        'menuHandle' => $this->menu->handle,
        'type' => SiteNodeType::class,
        'title' => 'Nowhere',
    ]);
})->throws(ToolCallException::class, 'Provide linkedSiteId');
