<?php

use Illuminate\Support\Facades\Log;
use Monolog\Handler\RotatingFileHandler;

it('writes TMS log lines to a file named after the current month', function () {
    $handler = Log::channel('tms')->getLogger()->getHandlers()[0];

    expect($handler)->toBeInstanceOf(RotatingFileHandler::class)
        ->and((fn () => $this->getTimedFilename())->call($handler))
        ->toBe(storage_path('logs/tms-'.date('Y-m').'.log'));
});

it('keeps every monthly TMS log file by default', function () {
    // maxFiles 0 means Monolog never deletes an old file.
    expect(config('logging.channels.tms.handler_with.maxFiles'))->toBe(0);
});
