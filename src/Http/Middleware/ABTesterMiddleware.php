<?php

namespace Thoughtco\StatamicABTester\Http\Middleware;

use Closure;
use Illuminate\Support\Collection;
use Statamic\Contracts\Entries\Entry;
use Statamic\Entries\AugmentedEntry;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Structures\AugmentedPage;
use Statamic\Structures\Page;
use Statamic\Support\Arr;
use Thoughtco\StatamicABTester\Facades\Experiment;
use WeakMap;

class ABTesterMiddleware
{
    public $abTesterExperiments = [];

    /**
     * The middleware handling the current request, if it has experiments to apply.
     */
    private static ?self $current = null;

    /**
     * The hook registries the augmentation hooks have been added to.
     *
     * Hooks are kept on the app, which under Octane lasts for the whole worker
     * rather than one request, so they're added once per registry and look up
     * the current request's experiments when they run.
     */
    private static ?WeakMap $hookedRegistries = null;

    private ?Collection $experiments = null;

    private ?Collection $alreadyAugmented = null;

    public function handle($request, Closure $next)
    {
        $experiments = Experiment::query()
            ->where('published', true)
            ->whereNull('completed_at')
            ->where('type', 'item')
            ->where(fn ($query) => $query->whereNull('start_at')->orWhere('start_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('end_at')->orWhere('end_at', '>=', now()))
            ->get()
            ->keyBy(fn ($experiment) => $experiment->get('item_id'));

        if ($experiments->isEmpty()) {
            return $next($request);
        }

        $this->experiments = $experiments;
        $this->alreadyAugmented = collect();
        $this->abTesterExperiments = [];

        $this->setupAugmentationHooks();

        $previous = static::$current;
        static::$current = $this;

        try {
            $response = $next($request);
        } finally {
            static::$current = $previous;
        }

        $response->headers->set('X-ABTester-Experiments', collect($this->abTesterExperiments)->filter()->unique()->sort()->join(','));

        return $response;
    }

    private function setupAugmentationHooks()
    {
        $registry = app('statamic.hooks');

        static::$hookedRegistries ??= new WeakMap;

        if (isset(static::$hookedRegistries[$registry])) {
            return $this;
        }

        static::$hookedRegistries[$registry] = true;

        $augmentFunction = function ($augmented, $next) {
            if (! $self = ABTesterMiddleware::current()) {
                return $next($augmented);
            }

            return $next($self->augment($this, $augmented));
        };

        Page::hook('augmented', $augmentFunction);
        app(Entry::class)::hook('augmented', $augmentFunction);

        return $this;
    }

    /**
     * @internal
     */
    public static function current(): ?self
    {
        return static::$current;
    }

    /**
     * @internal
     */
    public function augment($augmentable, $augmented)
    {
        $item = $augmented;

        if ($augmented instanceof AugmentedPage) {
            if (! $item = $augmentable->entry()) {
                return $augmented;
            }
        }

        $id = $item instanceof AugmentedEntry ? $item->get('id')->raw() : $item->id;

        if (! $experiment = $this->experiments->get($id)) {
            return $augmented;
        }

        if ($already = $this->alreadyAugmented->get($id)) {
            return $already;
        }

        $variant = null;

        if ($experiment->type() == 'item') {
            $variant = $experiment->chooseVariation();

            $experiment->recordHit($variant);

            $augmented = $this->populateVariationForItemExperiment(
                experiment: $experiment,
                item: $item,
                variant: $variant
            );

            $this->alreadyAugmented->put($id, $augmented);
        }

        if ($variant !== null) {
            $this->abTesterExperiments[] = $experiment->id().':'.$variant;

            session()->put('statamic.ab.'.$experiment->id(), $variant);
        }

        return $augmented;
    }

    public function populateVariationForItemExperiment($experiment, $item, $variant)
    {
        if ($variant == 1) {
            return $item;
        }

        $values = Arr::get($experiment->get('experiment_fields'), 'values', []);

        $entry = $item;

        if ($item instanceof AugmentedEntry) {
            $entry = EntryFacade::find($item->get('id')->raw());
        }

        // $data is private, so :shrug:
        $reflection = new \ReflectionClass($entry);
        $property = $reflection->getProperty('data');
        $property->setAccessible(true);
        $property->setValue($entry, $entry->data()->merge($values));

        if ($item instanceof AugmentedEntry) {
            $entry = new AugmentedEntry($entry);
        }

        return $entry;
    }
}
