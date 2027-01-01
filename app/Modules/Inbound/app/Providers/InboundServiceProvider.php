<?php

namespace Modules\Inbound\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Modules\Inbound\Services\JobTreadTestMailGuard;
use Modules\Inbound\Jobs\PollAdvancedMdChargesJob;
use Modules\Inbound\Jobs\PollJobTreadInvoicesJob;
use Modules\Inbound\Services\Connectors\JobTreadConnector;
use Modules\Inbound\Jobs\PollLawcusInvoicesJob;
use Modules\Inbound\Jobs\PollWaveInvoicesJob;
use Modules\Inbound\Jobs\RenewClioWebhooksJob;
use Modules\Inbound\Services\Connectors\ClioConnector;
use Modules\Inbound\Services\Connectors\LawcusConnector;
use Modules\Inbound\Services\Connectors\QuickBooksConnector;
use Modules\Inbound\Services\Connectors\WaveConnector;
use Modules\Inbound\Services\Connectors\ZohoConnector;
use Modules\Inbound\Services\Connectors\ZohoCrmConnector;
use Modules\Inbound\Services\PmsConnectorRegistry;
use Nwidart\Modules\Support\ModuleServiceProvider;

class InboundServiceProvider extends ModuleServiceProvider
{
    /**
     * The name of the module.
     */
    protected string $name = 'Inbound';

    /**
     * The lowercase version of the module name.
     */
    protected string $nameLower = 'inbound';

    /**
     * Command classes to register.
     *
     * @var string[]
     */
    // protected array $commands = [];

    /**
     * Provider classes to register.
     *
     * @var string[]
     */
    protected array $providers = [
        EventServiceProvider::class,
        RouteServiceProvider::class,
    ];

    public function register(): void
    {
        parent::register();

        $this->app->singleton(PmsConnectorRegistry::class, function ($app) {
            return new PmsConnectorRegistry([
                $app->make(ClioConnector::class),
                $app->make(ZohoConnector::class),
                $app->make(QuickBooksConnector::class),
                $app->make(LawcusConnector::class),
                $app->make(WaveConnector::class),
                $app->make(ZohoCrmConnector::class),
                $app->make(JobTreadConnector::class),
            ]);
        });
    }

    /**
     * Define module schedules.
     * 
     * @param $schedule
     */
    public function boot(): void
    {
        parent::boot();

        // JobTread live-account testing: only JobTreadTestMailGuard::ALLOWED is ever emailed.
        Event::listen(MessageSending::class, [JobTreadTestMailGuard::class, 'filter']);

        $this->app->booted(function () {
            $schedule = $this->app->make(Schedule::class);
            $schedule->job(PollAdvancedMdChargesJob::class)->everyFiveMinutes()
                ->withoutOverlapping()
                ->onOneServer();

            $schedule->job(PollWaveInvoicesJob::class)->everyFiveMinutes()
                ->withoutOverlapping()
                ->onOneServer();

            $schedule->job(PollLawcusInvoicesJob::class)->everyMinute()
                ->withoutOverlapping()
                ->onOneServer();

            // Trust Request links go out 2 minutes after they're picked up (runs in the
            // scheduler itself, so the wait holds with a sync queue too).
            $schedule->command('trust-links:send-due')->everyMinute()
                ->withoutOverlapping()
                ->onOneServer();

            // Backstop for JobTread's unsigned webhooks; also keeps grant keys in use.
            $schedule->job(PollJobTreadInvoicesJob::class)->everyFiveMinutes()
                ->withoutOverlapping()
                ->onOneServer();

            // Clio webhooks expire; renewed well ahead so bills and Trust Requests keep arriving.
            $schedule->job(RenewClioWebhooksJob::class)->dailyAt('03:00')
                ->withoutOverlapping()
                ->onOneServer();

            // TerminalHub card-present: catch up on missed webhooks and retry failed events.
            // Does nothing until the TERMINALHUB_SIGNING_* keys are set.
            $schedule->command('terminalhub:poll-events')->everyFiveMinutes()
                ->withoutOverlapping()
                ->onOneServer();

            // Monthly subscription links go out on the 1st; runs daily to catch up after downtime.
            $schedule->command('subscriptions:bill')->dailyAt('06:00')
                ->withoutOverlapping()
                ->onOneServer();

            // FluidPay card auto-pay: backstop for the webhook (records charges and declines).
            $schedule->command('subscriptions:fluidpay-sync')->hourlyAt(20)
                ->withoutOverlapping()
                ->onOneServer();
        });
    }
}
