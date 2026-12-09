<?php

use Illuminate\Http\Request;
use Statamic\Facades\Asset;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Thoughtco\StatamicABTester\Facades\Experiment;
use Thoughtco\StatamicABTester\Http\Middleware\ABTesterMiddleware;
use Thoughtco\StatamicABTester\Tests\TestCase;

uses(TestCase::class);

describe('AB Tester Middleware', function () {
    it('processes request without experiments', function () {
        $middleware = new ABTesterMiddleware;
        $request = Request::create('/');

        $response = $middleware->handle($request, function ($req) {
            return response('OK');
        });

        expect($response->getContent())->toBe('OK');
    });

    it('handles requests with active experiments', function () {
        $experiment = Experiment::make('test-experiment')
            ->title('Test Experiment')
            ->type('manual')
            ->published(true)
            ->data([
                'manual_fields' => [['handle' => 'variant_a', 'label' => 'Variant A']],
            ])
            ->save();

        $middleware = new ABTesterMiddleware;
        $request = Request::create('/');

        $response = $middleware->handle($request, function ($req) {
            return response('OK');
        });

        expect($response->getContent())->toBe('OK');
    });

    it('selects variant 2 with asset fields in replicator and returns valid asset reference', function () {
        // Create asset container
        $container = tap(AssetContainer::make('assets')
            ->disk('local'))
            ->save();

        // Create asset
        $asset = tap(Asset::make()
            ->container('assets')
            ->path('test-image.jpg'))
            ->save();

        // Create blueprint with replicator field containing asset field
        $blueprint = Blueprint::make('page');
        $blueprint
            ->setContents([
                'fields' => [
                    [
                        'handle' => 'title',
                        'field' => ['type' => 'text'],
                    ],
                    [
                        'handle' => 'content_blocks',
                        'field' => [
                            'type' => 'replicator',
                            'sets' => [
                                'image_block' => [
                                    'fields' => [
                                        [
                                            'handle' => 'image',
                                            'field' => [
                                                'type' => 'assets',
                                                'container' => 'assets',
                                                'max_files' => 1,
                                            ],
                                        ],
                                        [
                                            'handle' => 'caption',
                                            'field' => ['type' => 'text'],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ])
            ->setNamespace('collections.pages');

        $blueprint->save();

        // Create collection with blueprint
        $collection = Collection::make('pages');
        $collection->entryBlueprints(['page']);
        $collection->save();

        $entry = tap(Entry::make()
            ->collection('pages')
            ->blueprint('page')
            ->slug('test-page')
            ->data([
                'title' => 'Original Title',
                'content_blocks' => [
                    [
                        'type' => 'image_block',
                        'image' => $asset->path(),
                        'caption' => 'Original Caption',
                    ],
                ],
            ]))
            ->save();

        // Create experiment with variant 2 that includes asset field in replicator
        $experiment = tap(Experiment::make('test-experiment')
            ->title('Test Experiment')
            ->type('item')
            ->published(true)
            ->data([
                'item_id' => $entry->id(),
                'experiment_fields' => [
                    'values' => [
                        'title' => 'Updated Title',
                    ],
                ],
            ]))
            ->save();

        // Force variant 2 selection
        session()->put('statamic.ab.'.$experiment->id(), 2);

        $middleware = new ABTesterMiddleware;
        $request = Request::create('/');

        $response = $middleware->handle($request, function ($req) use ($entry) {
            $augmented = $entry->toAugmentedCollection();

            // Verify variant 2 data is applied
            expect($augmented->get('title')->value())->toBe('Updated Title');

            // Verify replicator has been updated
            $contentBlocks = $augmented->get('content_blocks')->value();
            expect($contentBlocks)->toHaveCount(1);

            $block = $contentBlocks[0];

            // Verify asset reference is valid and correct
            expect($block['image'])->not->toBeNull();
            $imageAsset = $block['image'];
            expect($imageAsset->path())->toBe('test-image.jpg');
            expect($imageAsset->container()->handle())->toBe('assets');

            return response('OK');
        });

        expect($response->getContent())->toBe('OK');
        expect($response->headers->get('X-ABTester-Experiments'))->toContain($experiment->id().':2');
    });

    it('does not stack augmentation hooks or apply them outside its request', function () {
        $collection = tap(Collection::make('pages'))->save();

        $entry = tap(Entry::make()
            ->collection('pages')
            ->slug('hooked-page')
            ->data(['title' => 'Original Title']))
            ->save();

        $experiment = tap(Experiment::make()
            ->title('Hook Experiment')
            ->type('item')
            ->published(true)
            ->data([
                'item_id' => $entry->id(),
                'experiment_fields' => ['values' => ['title' => 'Updated Title']],
            ]))
            ->save();

        session()->put('statamic.ab.'.$experiment->id(), 2);

        $hookCount = fn () => count(app('statamic.hooks')[get_class($entry)]['augmented'] ?? []);

        // under Octane the app (and its hooks) outlive a request, and the
        // middleware runs again for every request the worker handles
        foreach (range(1, 3) as $i) {
            $response = (new ABTesterMiddleware)->handle(Request::create('/'), function () use ($entry) {
                expect(Entry::find($entry->id())->toAugmentedCollection()->get('title')->value())->toBe('Updated Title');

                return response('OK');
            });

            expect($response->headers->get('X-ABTester-Experiments'))->toBe($experiment->id().':2');
        }

        expect($hookCount())->toBe(1);

        // one hit per request, not one per hook registered so far
        expect($experiment->resultsQuery()->where('type', 'hit')->count())->toBe(3);

        // and once the request is done its experiments no longer apply, e.g. to
        // a control panel request handled next by the same worker. (A fresh
        // instance, since the test cache store hands back the one that was
        // given variant values during the requests above.)
        $fresh = Entry::make()->collection('pages')->id($entry->id())->slug('hooked-page')->data(['title' => 'Original Title']);

        expect($fresh->toAugmentedCollection()->get('title')->value())->toBe('Original Title');
        expect($experiment->resultsQuery()->where('type', 'hit')->count())->toBe(3);
    });
});
