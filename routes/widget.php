<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use RunResq\Sensor\Widget\RelayController;

/*
 * The widget's relay. No `web` group: no session, no CSRF token and no cookie of any kind (the reporter is anonymous); the host may add middleware (a throttle)
 * through `runresq-sensor.widget.middleware`. The paths are the convention the widget's INTEGRATION_LOG contract proposes (`POST /runresq/report`, `GET /runresq/config`).
 */
Route::prefix((string) config('runresq-sensor.widget.prefix'))
    ->middleware((array) config('runresq-sensor.widget.middleware', []))
    ->group(function (): void {
        Route::post('report', [RelayController::class, 'report'])->name('runresq-sensor.widget.report');
        Route::get('config', [RelayController::class, 'config'])->name('runresq-sensor.widget.config');
        Route::get('runresq-widget.js', [RelayController::class, 'asset'])->name('runresq-sensor.widget.asset');
    });
