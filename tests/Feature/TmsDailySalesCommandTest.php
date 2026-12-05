<?php

use App\Models\Order;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

uses(Illuminate\Foundation\Testing\RefreshDatabase::class);

const TMS_ENDPOINT = 'https://tms.1utama.com.my/POS/POSService.svc/SendReceipts';

beforeEach(function () {
    config([
        'services.tms_receipts.endpoint' => TMS_ENDPOINT,
        'services.tms_receipts.authorization' => 'Basic test-token',
        'services.tms_receipts.is_test' => false,
    ]);
    $this->user = User::factory()->create();

    // Send each log channel to its own file so the tests can read the lines exactly as formatted.
    $this->logPath = tempnam(sys_get_temp_dir(), 'tms-log');
    $this->defaultLogPath = tempnam(sys_get_temp_dir(), 'default-log');
    config([
        'logging.default' => 'single',
        'logging.channels.single.path' => $this->defaultLogPath,
        'logging.channels.tms' => ['driver' => 'single', 'path' => $this->logPath],
    ]);
});

afterEach(function () {
    @unlink($this->logPath);
    @unlink($this->defaultLogPath);
});

function tmsOrderAt(int $userId, string $klDateTime): Order
{
    $order = Order::create([
        'user_id' => $userId, 'subtotal' => 100, 'tax' => 0, 'delivery_cost' => 0,
        'discount' => 0, 'total' => 100, 'profit' => 0, 'paid_amount' => 100,
        'due_amount' => 0, 'change_amount' => 0, 'payment_method' => 'cash',
        'delivery_method' => 'walk-in', 'status' => 'completed',
    ]);
    $order->created_at = CarbonImmutable::parse($klDateTime, 'Asia/Kuala_Lumpur');
    $order->save();

    return $order;
}

/** Context of every log line with the given message, decoded from the log file. */
function loggedContexts(string $logPath, string $message): array
{
    // The environment name before the level is "local" on a server and "testing" here.
    $pattern = '/^\[.*\] \w+\.[A-Z]+: '.preg_quote($message, '/').' (\{.*\})\s*$/u';

    return collect(file($logPath))
        ->map(fn (string $line) => preg_match($pattern, $line, $m) ? json_decode($m[1], true) : null)
        ->filter()
        ->values()
        ->all();
}

it('logs the request payload on a dry run without sending it', function () {
    Http::fake();
    $order = tmsOrderAt($this->user->id, '2026-12-04 15:22:09');

    $this->artisan('sales:check-daily', ['--date' => '2026-12-04', '--dry-run' => true])->assertSuccessful();

    $logged = loggedContexts($this->logPath, 'TMS POS API Request (dry run)');
    expect($logged)->toHaveCount(1)
        ->and($logged[0]['endpoint'])->toBe(TMS_ENDPOINT)
        ->and($logged[0]['payload'])->toHaveCount(1)
        ->and($logged[0]['payload'][0]['ReceiptNo'])->toBe((string) $order->id)
        ->and($logged[0]['payload'][0]['ReceiptDateAndTime2'])->toBe('2026-12-04 15:22:09')
        ->and($logged[0]['payload'][0]['IsTest'])->toBeFalse()
        ->and(loggedContexts($this->logPath, 'TMS POS API Request'))->toHaveCount(0)
        ->and(file_get_contents($this->defaultLogPath))->not->toContain('TMS');

    Http::assertNothingSent();
});

it('logs a dry run even when no TMS token is configured', function () {
    config(['services.tms_receipts.authorization' => null]);
    Http::fake();
    tmsOrderAt($this->user->id, '2026-12-04 15:22:09');

    $this->artisan('sales:check-daily', ['--date' => '2026-12-04', '--dry-run' => true])->assertSuccessful();

    expect(loggedContexts($this->logPath, 'TMS POS API Request (dry run)'))->toHaveCount(1);
    Http::assertNothingSent();
});

it('logs nothing as sent and makes no call when TMS is disabled and it is not a dry run', function () {
    config(['services.tms_receipts.authorization' => null]);
    Http::fake();
    tmsOrderAt($this->user->id, '2026-12-04 15:22:09');

    $this->artisan('sales:check-daily', ['--date' => '2026-12-04'])->assertFailed();

    expect(loggedContexts($this->logPath, 'TMS POS API Request'))->toHaveCount(0)
        ->and(loggedContexts($this->logPath, 'TMS POS API Request (dry run)'))->toHaveCount(0);
    Http::assertNothingSent();
});

it('logs the placeholder receipt on a dry run for a day with no sales', function () {
    config(['services.tms_receipts.authorization' => null]);
    Http::fake();

    $this->artisan('sales:check-daily', ['--date' => '2026-12-04', '--dry-run' => true])->assertSuccessful();

    $logged = loggedContexts($this->logPath, 'TMS POS API Request (dry run)');
    expect($logged)->toHaveCount(1)
        ->and($logged[0]['payload'])->toHaveCount(1)
        ->and($logged[0]['payload'][0]['ReceiptNo'])->toBe('0')
        ->and($logged[0]['payload'][0]['ReceiptDateAndTime2'])->toBe('2026-12-04 00:30:00')
        ->and($logged[0]['payload'][0]['GrandTotal'])->toBe(0.0);
    Http::assertNothingSent();
});

it('only includes orders from the requested date', function () {
    config(['services.tms_receipts.authorization' => null]);
    Http::fake();
    $wanted = tmsOrderAt($this->user->id, '2026-12-04 09:00:00');
    tmsOrderAt($this->user->id, '2026-12-05 09:00:00');

    $this->artisan('sales:check-daily', ['--date' => '2026-12-04', '--dry-run' => true])->assertSuccessful();

    $logged = loggedContexts($this->logPath, 'TMS POS API Request (dry run)');
    expect($logged)->toHaveCount(1)
        ->and(array_column($logged[0]['payload'], 'ReceiptNo'))->toBe([(string) $wanted->id]);
});

it('rejects a date that is not a real YYYY-MM-DD day', function (string $date) {
    Http::fake();

    $this->artisan('sales:check-daily', ['--date' => $date, '--dry-run' => true])
        ->expectsOutputToContain('Invalid date. Use --date=YYYY-MM-DD.')
        ->assertFailed();

    expect(loggedContexts($this->logPath, 'TMS POS API Request (dry run)'))->toHaveCount(0);
    Http::assertNothingSent();
})->with(['not-a-date', '2026-02-30', '2026-13-01', '04-12-2026', '2026-12-4']);

it('still sends the payload and logs it as a real request when it is not a dry run', function () {
    Http::fake([TMS_ENDPOINT => Http::response('true', 200)]);
    $order = tmsOrderAt($this->user->id, '2026-12-04 15:22:09');

    $this->artisan('sales:check-daily', ['--date' => '2026-12-04'])->assertSuccessful();

    Http::assertSent(function ($request) use ($order) {
        return $request->method() === 'PUT'
            && $request->hasHeader('Authorization', 'Basic test-token')
            && $request->data()[0]['ReceiptNo'] === (string) $order->id;
    });
    $requests = loggedContexts($this->logPath, 'TMS POS API Request');
    $responses = loggedContexts($this->logPath, 'TMS POS API Response');
    expect($requests)->toHaveCount(1)
        ->and($requests[0]['payload'][0]['ReceiptNo'])->toBe((string) $order->id)
        ->and($responses)->toHaveCount(1)
        ->and($responses[0]['status'])->toBe(200)
        ->and($responses[0]['body'])->toBe('true')
        ->and(loggedContexts($this->logPath, 'TMS POS API Request (dry run)'))->toHaveCount(0)
        ->and(loggedContexts($this->logPath, 'Daily sales check: Receipts sent'))->toHaveCount(1)
        ->and(file_get_contents($this->defaultLogPath))->not->toContain('TMS');
});
