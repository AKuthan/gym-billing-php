<?php

declare(strict_types=1);

namespace App\Providers;

use App\Gateways\FakeGateway;
use App\Gateways\PaymentGateway;
use App\Models\Club;
use App\Services\Payments\DunningSchedule;
use App\Services\Webhooks\WebhookSignature;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // The rest of the application only ever asks for the PaymentGateway interface.
        $this->app->singleton(PaymentGateway::class, function (): PaymentGateway {
            $driver = config('services.gateway.driver');

            return match ($driver) {
                'fake' => new FakeGateway,
                default => throw new InvalidArgumentException(sprintf(
                    'Unsupported payment gateway driver "%s".',
                    is_scalar($driver) ? (string) $driver : gettype($driver),
                )),
            };
        });

        $this->app->singleton(WebhookSignature::class, function (): WebhookSignature {
            $secret = config('services.gateway.webhook_secret');
            $tolerance = config('services.gateway.webhook_tolerance_seconds');

            return new WebhookSignature(
                secret: is_string($secret) ? $secret : '',
                toleranceSeconds: is_numeric($tolerance) ? (int) $tolerance : 300,
            );
        });

        $this->app->singleton(DunningSchedule::class, function (): DunningSchedule {
            $days = config('billing.dunning.retry_days');

            return new DunningSchedule(array_map(
                static fn (mixed $day): int => is_numeric($day) ? (int) $day : 0,
                is_array($days) ? $days : [],
            ));
        });
    }

    public function boot(): void
    {
        // Dates are immutable everywhere, so passing one around can never change it.
        Date::use(CarbonImmutable::class);

        Model::preventLazyLoading(! $this->app->isProduction());
        Model::preventSilentlyDiscardingAttributes();

        RateLimiter::for('api', function (Request $request): Limit {
            $club = $request->user();

            return Limit::perMinute(120)->by($club instanceof Club ? 'club:'.$club->id : 'ip:'.$request->ip());
        });
    }
}
