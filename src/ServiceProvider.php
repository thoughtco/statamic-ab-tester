<?php

namespace Thoughtco\StatamicABTester;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Statamic\Facades\CP\Nav;
use Statamic\Facades\Permission;
use Statamic\Facades\Stache;
use Statamic\Fields\Fieldtype;
use Statamic\Providers\AddonServiceProvider;
use Statamic\Statamic;
use Statamic\StaticCaching\StaticCacheManager;
use Thoughtco\StatamicABTester\StaticCaching\ABCacher;

class ServiceProvider extends AddonServiceProvider
{
    protected $tags = [
        Tags\ABTags::class,
    ];

    protected $routes = [
        'actions' => __DIR__.'/../routes/actions.php',
        'cp' => __DIR__.'/../routes/cp.php',
    ];

    protected $vite = [
        'input' => ['resources/js/cp.js'],
        'publicDirectory' => 'dist',
        'hotFile' => __DIR__.'/../dist/hot',
    ];

    public function boot()
    {
        parent::boot();

        $this->loadViewsFrom(__DIR__.'/../resources/views', 'ab');

        $this->mergeConfigFrom(__DIR__.'/../config/statamic-ab-tester.php', 'statamic-ab-tester');

        $this->publishes([
            __DIR__.'/../config/statamic-ab-tester.php' => config_path('statamic-ab-tester.php'),
        ], 'config');

        $migrationPaths = [
            __DIR__.'/../database/migrations/results',
        ];

        if (config('statamic-ab-tester.experiments.driver') == 'eloquent') {
            $migrationPaths[] = __DIR__.'/../database/migrations/experiments';
        }

        if (config('statamic-ab-tester.goals.driver') == 'eloquent') {
            $migrationPaths[] = __DIR__.'/../database/migrations/goals';
        }

        $this->loadMigrationsFrom($migrationPaths);

        $this->createAddonNavigation()
            ->createAddonExperimentRepository()
            ->createAddonGoalRepository()
            ->createAddonPermissions()
            ->pushAddonMiddleware()
            ->extendFieldConfigs()
            ->resetStateBetweenOctaneRequests();
    }

    public function register()
    {
        $this->createAddonCacheStrategy();
    }

    private function createAddonNavigation()
    {
        Nav::extend(function ($nav) {
            $nav->create(__('Experiments'))
                ->section(__('A/B Experiments'))
                ->route('ab.experiments.index')
                ->icon('labs-idea-experimental-flask');

            $nav->create(__('Goals'))
                ->section(__('A/B Experiments'))
                ->route('ab.goals.index')
                ->icon('favorite-trophy');
        });

        return $this;
    }

    private function createAddonExperimentRepository()
    {
        if (config('statamic-ab-tester.experiments.driver') == 'file') {
            Stache::registerStore((new Experiment\Stache\ExperimentStore)->directory(config('statamic-ab-tester.experiments.path')));
            Statamic::repository(Contracts\ExperimentRepository::class, Experiment\Stache\ExperimentRepository::class);
        } elseif (config('statamic-ab-tester.experiments.driver') == 'eloquent') {
            Statamic::repository(Contracts\ExperimentRepository::class, Experiment\Eloquent\ExperimentRepository::class);
        }

        return $this;
    }

    private function createAddonGoalRepository()
    {
        if (config('statamic-ab-tester.goals.driver') == 'file') {
            Stache::registerStore((new Goal\Stache\GoalStore)->directory(config('statamic-ab-tester.goals.path')));
            Statamic::repository(Contracts\GoalRepository::class, Goal\Stache\GoalRepository::class);
        } elseif (config('statamic-ab-tester.goals.driver') == 'eloquent') {
            Statamic::repository(Contracts\GoalRepository::class, Goal\Eloquent\GoalRepository::class);
        }

        return $this;
    }

    private function createAddonPermissions()
    {
        Permission::group('ab-tester', 'A/B Tester', function () {
            Permission::register('create a/b experiments')
                ->label(__('Create Experiments'))
                ->description(__('Enable the action on item views to create experiments.'));

            Permission::register('create a/b goals')
                ->label(__('Create Goals'))
                ->description(__('Enable the action on item views to create experiments.'));
        });

        return $this;
    }

    private function createAddonCacheStrategy()
    {
        config()->set('statamic.static_caching.strategies.ab', [
            'driver' => 'ab',
        ]);

        // use the same store as Statamic's own strategies - the dedicated
        // static_cache store when the app defines one, so clearing the
        // default cache doesn't wipe statically cached pages too
        app(StaticCacheManager::class)->extend('ab', function ($app, $config) {
            return new ABCacher($app[StaticCacheManager::class]->cacheStore(), $config);
        });

        return $this;
    }

    /**
     * Under Octane the app boots once per worker, so anything kept between calls
     * (like statics) lasts for every request the worker handles, not just one.
     */
    private function resetStateBetweenOctaneRequests()
    {
        // Listened for by name, since Octane isn't necessarily installed.
        Event::listen('Laravel\Octane\Events\RequestReceived', function () {
            Tags\ABTags::$jsHasBeenRendered = false;
        });

        return $this;
    }

    private function pushAddonMiddleware()
    {
        Route::prependMiddlewareToGroup('web', Http\Middleware\ABTesterMiddleware::class);

        return $this;
    }

    private function extendFieldConfigs()
    {
        Fieldtype::appendConfigField('ab_tester_enable', [
            'type' => 'toggle',
            'display' => __('Allow this field to be A/B tested'),
            'default' => config('statamic-ab-tester.blueprint_fields_approach') == 'opt-out',
        ]);

        return $this;
    }
}
