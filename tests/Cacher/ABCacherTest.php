<?php

use Illuminate\Cache\Repository;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\ResponsePrepared;
use Illuminate\Support\Facades\Cache;
use Thoughtco\StatamicABTester\Facades\Experiment;
use Thoughtco\StatamicABTester\StaticCaching\ABCacher;
use Thoughtco\StatamicABTester\Tests\TestCase;

uses(TestCase::class);

// The cacher is resolved once by Statamic's static cache manager, so under Octane
// the same instance handles every request a worker serves. These tests use one
// instance across several requests to catch state carried from one to the next.

function abCacheStore(): Repository
{
    return Cache::store('array');
}

function abCacheKey(string $hash): string
{
    return 'static-cache:responses:'.$hash;
}

function abVariationHash(string $url, string $experiments): string
{
    return md5($url).':'.md5($experiments);
}

function abSeedPage(string $url, string $content, ?string $experiments = null): void
{
    abCacheStore()->forever(abCacheKey(md5($url)), [
        'content' => $content,
        'headers' => $experiments ? ['x-abtester-experiments' => [$experiments]] : [],
        'status' => 200,
    ]);
}

function abCachePage(ABCacher $cacher, Request $request, string $content, ?string $experiments = null): void
{
    $cacher->cachePage($request, $content);

    // ApplicationCacher stores the page once the response has been prepared
    $response = response($content);

    if ($experiments) {
        $response->headers->set('X-ABTester-Experiments', $experiments);
    }

    event(new ResponsePrepared($request, $response));
}

function abItemExperiment()
{
    return tap(Experiment::make()
        ->title('Item test')
        ->type('item')
        ->published(true)
        ->data(['item_id' => 'some-entry']))
        ->save();
}

describe('AB Cacher', function () {
    beforeEach(function () {
        abCacheStore()->flush();

        $this->cacher = new ABCacher(abCacheStore(), []);
    });

    it('extends half caching', function () {
        expect($this->cacher)->toBeInstanceOf(ABCacher::class);
    });

    it('serves pages without experiments from the url key', function () {
        abSeedPage('http://localhost/plain', 'Plain page');

        $request = Request::create('http://localhost/plain');

        expect($this->cacher->hasCachedPage($request))->toBeTrue();
        expect($this->cacher->getCachedPage($request)->content)->toBe('Plain page');
    });

    it('serves the url key when the visitor matches the cached variation', function () {
        $experiment = abItemExperiment();
        session()->put('statamic.ab.'.$experiment->id(), 1);

        abSeedPage('http://localhost/x', 'X variant 1', $experiment->id().':1');

        $request = Request::create('http://localhost/x');

        expect($this->cacher->hasCachedPage($request))->toBeTrue();
        expect($this->cacher->getCachedPage($request)->content)->toBe('X variant 1');
    });

    it('stores a visitors variation under its own key and serves it on the next request', function () {
        $experiment = abItemExperiment();
        $header = $experiment->id().':2';
        session()->put('statamic.ab.'.$experiment->id(), 2);

        abSeedPage('http://localhost/x', 'X variant 1', $experiment->id().':1');

        $request = Request::create('http://localhost/x');

        expect($this->cacher->hasCachedPage($request))->toBeFalse();

        abCachePage($this->cacher, $request, 'X variant 2', $header);

        expect(abCacheStore()->get(abCacheKey(abVariationHash('http://localhost/x', $header)))['content'] ?? null)->toBe('X variant 2');
        expect(abCacheStore()->get(abCacheKey(md5('http://localhost/x')))['content'])->toBe('X variant 1');
        expect(abCacheStore()->get(abCacheKey('1')))->toBeNull();

        // the variation is tracked against the real url, so invalidating the url removes it
        expect($this->cacher->getUrls('http://localhost')->all())
            ->toBe([abVariationHash('http://localhost/x', $header) => '/x']);

        $next = Request::create('http://localhost/x');

        expect($this->cacher->hasCachedPage($next))->toBeTrue();
        expect($this->cacher->getCachedPage($next)->content)->toBe('X variant 2');
    });

    it('does not carry a variation lookup over to the next request', function () {
        $experiment = abItemExperiment();
        session()->put('statamic.ab.'.$experiment->id(), 2);

        abSeedPage('http://localhost/x', 'X variant 1', $experiment->id().':1');
        abSeedPage('http://localhost/y', 'Y page');

        // request for X misses its variation...
        expect($this->cacher->hasCachedPage(Request::create('http://localhost/x')))->toBeFalse();

        // ...and the next request on the same cacher, for Y, is still a hit for Y
        $y = Request::create('http://localhost/y');

        expect($this->cacher->hasCachedPage($y))->toBeTrue();
        expect($this->cacher->getCachedPage($y)->content)->toBe('Y page');

        // and an uncached page after that is stored under its own url key
        $z = Request::create('http://localhost/z');

        expect($this->cacher->hasCachedPage($z))->toBeFalse();

        abCachePage($this->cacher, $z, 'Z page');

        expect(abCacheStore()->get(abCacheKey(md5('http://localhost/z')))['content'] ?? null)->toBe('Z page');
        expect(abCacheStore()->get(abCacheKey('1')))->toBeNull();
    });

    it('does not serve a served variation for the next url', function () {
        $experiment = abItemExperiment();
        $header = $experiment->id().':2';
        session()->put('statamic.ab.'.$experiment->id(), 2);

        abSeedPage('http://localhost/x', 'X variant 1', $experiment->id().':1');
        abCacheStore()->forever(abCacheKey(abVariationHash('http://localhost/x', $header)), [
            'content' => 'X variant 2',
            'headers' => ['x-abtester-experiments' => [$header]],
            'status' => 200,
        ]);

        $x = Request::create('http://localhost/x');

        expect($this->cacher->hasCachedPage($x))->toBeTrue();
        expect($this->cacher->getCachedPage($x)->content)->toBe('X variant 2');

        $y = Request::create('http://localhost/y');

        expect($this->cacher->hasCachedPage($y))->toBeFalse();

        abCachePage($this->cacher, $y, 'Y page');

        expect(abCacheStore()->get(abCacheKey(md5('http://localhost/y')))['content'] ?? null)->toBe('Y page');
        expect(abCacheStore()->get(abCacheKey(abVariationHash('http://localhost/x', $header)))['content'])->toBe('X variant 2');

        $nextY = Request::create('http://localhost/y');

        expect($this->cacher->hasCachedPage($nextY))->toBeTrue();
        expect($this->cacher->getCachedPage($nextY)->content)->toBe('Y page');
    });

    it('does not reuse one requests lookup when getting another requests page', function () {
        $experiment = abItemExperiment();
        $header = $experiment->id().':2';
        session()->put('statamic.ab.'.$experiment->id(), 2);

        abSeedPage('http://localhost/x', 'X variant 1', $experiment->id().':1');
        abCacheStore()->forever(abCacheKey(abVariationHash('http://localhost/x', $header)), [
            'content' => 'X variant 2',
            'headers' => [],
            'status' => 200,
        ]);
        abSeedPage('http://localhost/y', 'Y page');

        expect($this->cacher->hasCachedPage(Request::create('http://localhost/x')))->toBeTrue();

        expect($this->cacher->getCachedPage(Request::create('http://localhost/y'))->content)->toBe('Y page');
    });

    it('invalidates urls from the real url index after a variation request', function () {
        $experiment = abItemExperiment();
        session()->put('statamic.ab.'.$experiment->id(), 2);

        $y = Request::create('http://localhost/y');
        $this->cacher->hasCachedPage($y);
        abCachePage($this->cacher, $y, 'Y page');

        abSeedPage('http://localhost/x', 'X variant 1', $experiment->id().':1');
        $this->cacher->hasCachedPage(Request::create('http://localhost/x'));

        $this->cacher->invalidateUrl('/y', 'http://localhost');

        expect(abCacheStore()->get(abCacheKey(md5('http://localhost/y'))))->toBeNull();
    });
});
