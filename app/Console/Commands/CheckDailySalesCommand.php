<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Models\ShopSettings;
use App\Services\TmsReceiptService;
use Carbon\Carbon;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class CheckDailySalesCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'sales:check-daily
        {--date= : Consolidate this KL date instead of today (YYYY-MM-DD)}
        {--dry-run : Build and log the payload without sending it to TMS}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Consolidate and send all finalized daily receipts to TMS at end of day. Cancelled orders are excluded. Sends a dummy receipt if no sales exist.';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $dateOption = (string) $this->option('date');

        if ($dateOption !== '') {
            try {
                $date = Carbon::createFromFormat('!Y-m-d', $dateOption, 'Asia/Kuala_Lumpur');
            } catch (InvalidFormatException) {
                $date = false;
            }

            // Carbon rolls an impossible date such as 2026-02-30 over to the next month
            if ($date === false || $date->format('Y-m-d') !== $dateOption) {
                $this->error('Invalid date. Use --date=YYYY-MM-DD.');

                return Command::FAILURE;
            }
        } else {
            $date = Carbon::today('Asia/Kuala_Lumpur');
        }

        $dryRun = (bool) $this->option('dry-run');
        $log = Log::channel('tms');

        // Only non-deleted (non-cancelled) orders count as finalized sales
        $orders = Order::whereDate('created_at', $date)->get();
        $orderCount = $orders->count();

        $this->info("Consolidating sales for {$date->format('Y-m-d')}");
        $this->info("Finalized orders: {$orderCount}");

        try {
            $tmsService = app(TmsReceiptService::class);

            // A dry run never calls TMS, so it does not need the Authorization token
            if (!$tmsService->isEnabled() && !$dryRun) {
                $this->error('TMS Receipt Service is not enabled (missing authorization token).');
                $log->warning('Daily sales check: TMS service not enabled', [
                    'date' => $date->format('Y-m-d'),
                ]);
                return Command::FAILURE;
            }

            $receipts = $orderCount === 0
                ? [$this->buildDummyReceiptPayload($date)]
                : $orders->map(fn (Order $order) => $tmsService->buildReceiptPayload($order))->toArray();

            if ($dryRun) {
                $payload = $tmsService->logDryRun($receipts);

                $this->info('✓ Dry run: logged the payload for '.count($payload).' receipt(s); nothing was sent to TMS.');
                $log->info('Daily sales check: Dry run', [
                    'date' => $date->format('Y-m-d'),
                    'receipt_count' => count($payload),
                ]);

                return Command::SUCCESS;
            }

            if ($orderCount === 0) {
                // No finalized sales (none created, or all cancelled) — send dummy
                $this->warn('No finalized sales for today. Sending dummy receipt to TMS...');

                $success = $tmsService->sendReceipts($receipts);

                if ($success) {
                    $this->info('✓ Dummy receipt sent successfully to TMS.');
                    $log->info('Daily sales check: Dummy receipt sent', [
                        'date' => $date->format('Y-m-d'),
                        'payload' => $receipts[0],
                    ]);
                    return Command::SUCCESS;
                } else {
                    $this->error('✗ Failed to send dummy receipt to TMS.');
                    $log->error('Daily sales check: Failed to send dummy receipt', [
                        'date' => $date->format('Y-m-d'),
                    ]);
                    return Command::FAILURE;
                }
            }

            // Batch-send all finalized receipts for this date
            $this->info("Sending {$orderCount} receipt(s) to TMS...");

            $success = $tmsService->sendReceipts($receipts);

            if ($success) {
                $this->info("✓ {$orderCount} receipt(s) sent successfully to TMS.");
                $log->info('Daily sales check: Receipts sent', [
                    'date' => $date->format('Y-m-d'),
                    'order_count' => $orderCount,
                ]);
                return Command::SUCCESS;
            } else {
                $this->error('✗ Failed to send receipts to TMS.');
                $log->error('Daily sales check: Failed to send receipts', [
                    'date' => $date->format('Y-m-d'),
                    'order_count' => $orderCount,
                ]);
                return Command::FAILURE;
            }

        } catch (\Throwable $e) {
            $this->error("Exception: {$e->getMessage()}");
            $log->error('Daily sales check: Exception occurred', [
                'date' => $date->format('Y-m-d'),
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return Command::FAILURE;
        }
    }
    
    /**
     * Build a dummy receipt payload with all zero values.
     */
    protected function buildDummyReceiptPayload(Carbon $date): array
    {
        $settings = ShopSettings::first();
        
        // Use 12:30 AM on the given date for the receipt
        $receiptDateTime = $date->copy()->setTime(0, 30, 0);
        
        return [
            'ReceiptNo'           => '0',
            'ReceiptDateAndTime2' => $receiptDateTime->format('Y-m-d H:i:s'),
            'SubTotal'            => 0.0,
            'DiscountPercent'     => 0.0,
            'DiscountAmount'      => 0.0,
            'GstPercent'          => $settings ? (float) $settings->tax_percentage : 0.0,
            'GstAmount'           => 0.0,
            'GrandTotal'          => 0.0,
            'IsVoid'              => false,
        ];
    }
}

