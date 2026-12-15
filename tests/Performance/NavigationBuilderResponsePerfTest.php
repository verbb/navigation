<?php

declare(strict_types=1);

use Tests\Support\Fixtures\NavigationFixtureFactory as F;
use Tests\Support\Performance\QueryProfiler;
use verbb\navigation\controllers\BuilderController;
use verbb\navigation\controllers\BuildSessionsController;
use verbb\navigation\Navigation;

it('returns builder nodes after a status change without a query per node', function() {
    $profileFor = function(int $roots, int $children): array {
        $menu = F::menu();
        $nodes = F::wideCustomNodes($menu, $roots, $children);
        $leaf = end($nodes);
        $expectedParents = [];

        foreach ($nodes as $node) {
            $expectedParents[$node->id] = $node->level > 1 ? $node->getParent()?->id : null;
        }

        return boundaryRequest(function() use ($menu, $leaf, $expectedParents) {
            // The builder runs in CP requests, where node queries don't wire hierarchy. Sites reads the web
            // session key in CP requests, so give the console user component one, as the builder state test does.
            Craft::$app->request->setIsCpRequest(true);
            // CP action responses validate the redirect body param, which needs a validation key
            Craft::$app->request->cookieValidationKey = 'navigation-builder-response-test';
            $previousUser = Craft::$app->getUser();
            $user = new class () extends craft\console\User {
                public string $idParam = '__id';
            };
            Craft::$app->set('user', $user);
            $user->setIdentity(craft\elements\User::find()->admin()->one());

            $run = function(string $status) use ($menu, $leaf) {
                Craft::$app->request->setBodyParams(['menuId' => $menu->id, 'siteId' => $leaf->siteId, 'nodeIds' => [$leaf->id], 'status' => $status]);
                Craft::$app->set('response', new craft\web\Response());

                return (new BuilderController('builder', Navigation::$plugin))->actionSetNodeStatus();
            };

            try {
                $run('disabled');
                $response = null;
                $profile = QueryProfiler::profile(function() use ($run, &$response) {
                    return $response = $run('enabled');
                });
            } finally {
                Craft::$app->set('user', $previousUser);
                Craft::$app->request->setIsCpRequest(false);
            }

            expect($response->data['nodes'])->toHaveCount(count($expectedParents));

            foreach ($response->data['nodes'] as $serialized) {
                expect($serialized['parentId'])->toBe($expectedParents[$serialized['id']]);
            }

            return $profile;
        });
    };

    $small = $profileFor(2, 2);
    $large = $profileFor(5, 5);

    fwrite(STDERR, "\nBuilder status response queries: " . json_encode(['6 nodes' => $small['queries'], '30 nodes' => $large['queries']]) . "\n");
    expect($large['queries'] - $small['queries'])->toBeLessThanOrEqual(2);
})->group('perf');

it('returns builder nodes after unstaging a delete without a query per node', function() {
    $profileFor = function(int $roots, int $children): array {
        $menu = F::menu();
        $nodes = F::wideCustomNodes($menu, $roots, $children);
        $leaf = end($nodes);
        $expectedParents = [];

        foreach ($nodes as $node) {
            $expectedParents[$node->id] = $node->level > 1 ? $node->getParent()?->id : null;
        }

        return boundaryRequest(function() use ($menu, $leaf, $expectedParents) {
            // Same CP request setup as the status change test
            Craft::$app->request->setIsCpRequest(true);
            Craft::$app->request->cookieValidationKey = 'navigation-builder-response-test';
            $previousUser = Craft::$app->getUser();
            $user = new class () extends craft\console\User {
                public string $idParam = '__id';
            };
            Craft::$app->set('user', $user);
            $user->setIdentity(craft\elements\User::find()->admin()->one());
            $buildSessions = Navigation::$plugin->getBuildSessions();

            $run = function() use ($menu, $leaf, $buildSessions) {
                $buildSessions->stageDelete($buildSessions->getOrCreate($menu->id, $leaf->siteId), $leaf);
                Craft::$app->request->setBodyParams(['menuId' => $menu->id, 'siteId' => $leaf->siteId, 'nodeId' => $leaf->id]);
                Craft::$app->set('response', new craft\web\Response());

                return (new BuildSessionsController('build-sessions', Navigation::$plugin))->actionUnstageDelete();
            };

            try {
                $run();
                $response = null;
                $profile = QueryProfiler::profile(function() use ($run, &$response) {
                    return $response = $run();
                });
            } finally {
                Craft::$app->set('user', $previousUser);
                Craft::$app->request->setIsCpRequest(false);
                Craft::$app->request->setBodyParams([]);
            }

            expect($response->data['nodes'])->toHaveCount(count($expectedParents));

            foreach ($response->data['nodes'] as $serialized) {
                expect($serialized['parentId'])->toBe($expectedParents[$serialized['id']]);
            }

            return $profile;
        });
    };

    $small = $profileFor(2, 2);
    $large = $profileFor(5, 5);

    fwrite(STDERR, "\nBuilder unstage delete response queries: " . json_encode(['6 nodes' => $small['queries'], '30 nodes' => $large['queries']]) . "\n");
    expect($large['queries'] - $small['queries'])->toBeLessThanOrEqual(2);
})->group('perf');
