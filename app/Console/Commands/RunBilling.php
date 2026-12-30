<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Billing\BillSubscription;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Console\Command;
use Throwable;

final class RunBilling extends Command
{
    protected $signature = 'billing:run {--date= : Bill as of this date (Y-m-d). Defaults to today.}';

    protected $description = 'Generate invoices for all subscriptions that are due';

    public function handle(BillSubscription $billSubscription): int
    {
        $option = $this->option('date');

        try {
            $date = is_string($option) && $option !== ''
                ? CarbonImmutable::createFromFormat('!Y-m-d', $option)
                : CarbonImmutable::today();
        } catch (InvalidFormatException) {
            $date = null;
        }

        if (! $date instanceof CarbonImmutable) {
            $this->error('The --date option must be a date in Y-m-d format.');

            return self::INVALID;
        }

        $created = 0;
        $failed = 0;

        // Each subscription is billed in its own transaction: one bad row must
        // not roll back or block the invoices of everybody else.
        Subscription::query()
            ->dueOn($date)
            ->select('id')
            ->chunkById(200, function ($subscriptions) use ($billSubscription, $date, &$created, &$failed): void {
                foreach ($subscriptions as $subscription) {
                    try {
                        if ($billSubscription->handle($subscription->id, $date) !== null) {
                            $created++;
                        }
                    } catch (Throwable $exception) {
                        $failed++;
                        report($exception);
                        $this->warn(sprintf('Subscription %d failed: %s', $subscription->id, $exception->getMessage()));
                    }
                }
            });

        $this->info(sprintf('Billing run for %s: %d invoice(s) created, %d failure(s).', $date->toDateString(), $created, $failed));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
