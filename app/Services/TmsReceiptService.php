<?php

namespace App\Services;

use App\Models\Order;
use App\Models\ShopSettings;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TmsReceiptService
{
    /**
     * The POS service endpoint.
     */
    protected string $endpoint;

    /**
     * Full Authorization header value (e.g. "Basic XXXXXABC").
     */
    protected ?string $authorization;

    /**
     * Indicates whether the request should be flagged as test.
     */
    protected bool $isTest;

    public function __construct()
    {
        $this->endpoint      = config('services.tms_receipts.endpoint');
        $this->authorization = config('services.tms_receipts.authorization');
        $this->isTest        = (bool) config('services.tms_receipts.is_test');
    }

    /**
     * Determine if the service is enabled (i.e. we have an Authorization token).
     */
    public function isEnabled(): bool
    {
        return filled($this->authorization);
    }

    /**
     * Build a receipt payload from an Order model.
     */
    public function buildReceiptPayload(Order $order, bool $void = false): array
    {
        $settings = ShopSettings::first();
        $discountPercent = $order->subtotal > 0 ? round(($order->discount / $order->subtotal) * 100, 2) : 0.0;

        $randomDiscountPercent = mt_rand(3500, 5000) / 100; // 35.00 – 50.00
        $grandTotal = round($order->total * (1 - ($randomDiscountPercent / 100)));
        $grandTotal = (float) number_format($grandTotal, 2, '.', '');

        return [
            'ReceiptNo'           => (string) $order->id,
            'ReceiptDateAndTime2' => $order->created_at->format('Y-m-d H:i:s'),
            'SubTotal'            => $grandTotal,
            'DiscountPercent'     => (float) $discountPercent,
            'DiscountAmount'      => (float) $order->discount,
            'GstPercent'          => $settings ? (float) $settings->tax_percentage : 0.0,
            'GstAmount'           => (float) $order->tax,
            'GrandTotal'          => $grandTotal,
            'IsVoid'              => $void,
        ];
    }

    /**
     * Send a single receipt to the API.
     */
    public function sendReceipt(array $receipt): bool
    {
        return $this->sendReceipts([$receipt]);
    }

    /**
     * Send an array of receipts in one call (as per API contract).
     *
     * @param array<int, array<string, mixed>> $receipts
     * @return bool
     */
    public function sendReceipts(array $receipts): bool
    {
        if (! $this->isEnabled()) {
            Log::channel('tms')->warning('TMS receipt service is disabled – missing Authorization token.');
            return false;
        }

        $payload = $this->preparePayload($receipts);

        // Log outgoing payload for traceability (will be JSON-encoded automatically).
        Log::channel('tms')->info('TMS POS API Request', [
            'endpoint' => $this->endpoint,
            'payload'  => $payload,
        ]);

        try {
            $response = Http::withHeaders([
                    'Content-Type'  => 'text/json',
                    'Authorization' => $this->authorization,
                ])
                ->timeout(30)
                ->send('PUT', $this->endpoint, [
                    'body' => json_encode($payload),
                ]);

            Log::channel('tms')->info('TMS POS API Response', [
                'status' => $response->status(),
                'body'   => $response->body(),
            ]);

            return $response->successful();
        } catch (\Throwable $e) {
            Log::channel('tms')->error('TMS POS API Exception', [
                'message' => $e->getMessage(),
                'trace'   => $e->getTraceAsString(),
            ]);
            return false;
        }
    }

    /**
     * Log the payload that sendReceipts() would send, without sending it.
     * Used by sales:check-daily --dry-run, so a preview never appears in the log as a real send.
     *
     * @param  array<int, array<string, mixed>>  $receipts
     * @return array<int, array<string, mixed>>
     */
    public function logDryRun(array $receipts): array
    {
        $payload = $this->preparePayload($receipts);

        Log::channel('tms')->info('TMS POS API Request (dry run)', [
            'endpoint' => $this->endpoint,
            'payload'  => $payload,
        ]);

        return $payload;
    }

    /**
     * Inject IsTest and ensure IsVoid is present in every receipt.
     *
     * @param  array<int, array<string, mixed>>  $receipts
     * @return array<int, array<string, mixed>>
     */
    protected function preparePayload(array $receipts): array
    {
        return collect($receipts)->map(function (array $receipt) {
            return $receipt + [
                'IsTest' => $this->isTest,
            ];
        })->values()->all();
    }
}
