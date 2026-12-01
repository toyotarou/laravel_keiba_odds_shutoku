<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to the "home" route for your application.
     *
     * This is used by Laravel authentication to redirect users after login.
     *
     * @var string
     */
    public const HOME = '/home';

    /**
     * The controller namespace for the application.
     *
     * When present, controller route declarations will automatically be prefixed with this namespace.
     *
     * @var string|null
     */
    // protected $namespace = 'App\\Http\\Controllers';

    /**
     * Define your route model bindings, pattern filters, etc.
     *
     * @return void
     */
    public function boot()
    {
        $this->configureRateLimiting();

        $this->routes(function () {
            Route::prefix('api')
                ->middleware('api')
                ->namespace($this->namespace)
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->namespace($this->namespace)
                ->group(base_path('routes/web.php'));
        });
    }

    /**
     * Configure the rate limiters for the application.
     *
     * @return void
     */
    protected function configureRateLimiting()
    {
        RateLimiter::for('api', function (Request $request) {
            // return Limit::perMinute(60)->by(optional($request->user())->id ?: $request->ip());
            // return Limit::perMinute(300)->by(optional($request->user())->id ?: $request->ip());   // 旧（20261201 まで）
            // @ANCHOR-20261201-API-RATE-LIMIT  11/28 東京9R「予期せぬエラーが発生しました」の原因。
            //   よっしーさんのiPhone（iCloudプライベートリレー経由のIP）が、AI予想の待ち受けと画面の読み直しで
            //   1分に300回を超え、14:11:52〜14:12:20 に全APIが 429（回数制限）になって画面がエラーになった（公開の締切 14:12:30 の直前）。
            //   プライベートリレーのIPは他の人と共有されることもあるので、上限を1分1200回に上げる。
            return Limit::perMinute(1200)->by(optional($request->user())->id ?: $request->ip());
        });
    }
}
