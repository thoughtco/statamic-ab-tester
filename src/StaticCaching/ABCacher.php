<?php

namespace Thoughtco\StatamicABTester\StaticCaching;

use Illuminate\Http\Request;
use Statamic\StaticCaching\Cachers\ApplicationCacher;
use Statamic\StaticCaching\Page;
use Statamic\Support\Arr;
use Statamic\Support\Str;
use Thoughtco\StatamicABTester\Facades\Experiment;
use WeakMap;

class ABCacher extends ApplicationCacher
{
    /**
     * The outcome of the last lookup for each request: the key its page is cached
     * (or would be cached) under, and the cached page if there is one.
     *
     * The static cache manager resolves this cacher once, so under Octane one
     * instance serves every request a worker handles. Keying lookups by the
     * request means nothing found for one request is used for another, and
     * entries go away along with their request.
     *
     * @var WeakMap<Request, array{key: string, page: array|null}>
     */
    private WeakMap $lookups;

    /**
     * The url being cached by cachePage(), and the key it's cached under.
     */
    private ?array $caching = null;

    public function __construct($cache, $config)
    {
        parent::__construct($cache, $config);

        $this->lookups = new WeakMap;
    }

    public function hasCachedPage(Request $request)
    {
        $this->lookups[$request] = $lookup = $this->lookUp($request);

        return (bool) $lookup['page'];
    }

    public function getCachedPage(Request $request)
    {
        if (! isset($this->lookups[$request])) {
            $this->hasCachedPage($request);
        }

        if (! $cachedPage = $this->lookups[$request]['page']) {
            return null;
        }

        return new Page($cachedPage['content'], $cachedPage['headers'], $cachedPage['status'] ?? 200);
    }

    public function cachePage(Request $request, $content)
    {
        // Pages are cached under the key their lookup found for this request, so a
        // visitor's variation is cached under its own key rather than the url's.
        // Without a lookup (e.g. a shared error page) it's the url's own key.
        $this->caching = isset($this->lookups[$request])
            ? ['url' => $this->getUrl($request), 'key' => $this->lookups[$request]['key']]
            : null;

        try {
            parent::cachePage($request, $content);
        } finally {
            $this->caching = null;
        }
    }

    protected function makeHash($url)
    {
        if ($this->caching && $this->caching['url'] === $url) {
            return $this->caching['key'];
        }

        return parent::makeHash($url);
    }

    private function lookUp(Request $request): array
    {
        $key = parent::makeHash($this->getUrl($request));

        if (! $cachedPage = $this->getFromCache($key)) {
            return ['key' => $key, 'page' => null];
        }

        if (! $header = Arr::get($cachedPage['headers'], 'x-abtester-experiments')) {
            return ['key' => $key, 'page' => $cachedPage];
        }

        if (is_array($header)) {
            $header = array_shift($header);
        }

        $cachedExperiments = collect(explode(',', $header))
            ->unique()
            ->mapWithKeys(fn ($header) => [Str::before($header, ':') => Str::after($header, ':')])
            ->sort();

        $requestExperiments = $cachedExperiments
            ->map(function ($variation, $experimentId) {
                if (! $experiment = Experiment::find($experimentId)) {
                    return;
                }

                $variation = $experiment->chooseVariation();

                // if we haven't already hit this experiment, then log a hit
                if (! session()->get('statamic.ab.'.$experiment->id())) {
                    session()->put('statamic.ab.'.$experiment->id(), $variation);

                    $experiment->recordHit($variation);
                }

                return $variation;
            })
            ->filter();

        $requestExperimentsAsHeader = $requestExperiments->map(fn ($v, $e) => $e.':'.$v)->join(',');

        if ($cachedExperiments->map(fn ($v, $e) => $e.':'.$v)->join(',') === $requestExperimentsAsHeader) {
            return ['key' => $key, 'page' => $cachedPage];
        }

        $key = $key.':'.md5($requestExperimentsAsHeader);

        return ['key' => $key, 'page' => $this->getFromCache($key) ?: null];
    }

    private function getFromCache(string $key)
    {
        return $this->cache->get($this->normalizeKey('responses:'.$key));
    }
}
