<?php

declare(strict_types=1);

use AgentDesk\Sensor\Widget\RelayController;
use Illuminate\Support\Facades\Route;

/*
 * The widget's relay (#443-B). No `web` group: no session, no CSRF token and no cookie of any kind (the reporter is anonymous); the host may add middleware (a throttle)
 * through `agentdesk-sensor.widget.middleware`. The paths are the convention the widget's INTEGRATION_LOG contract proposes (`POST /agentdesk/report`, `GET /agentdesk/config`).
 */
Route::prefix((string) config('agentdesk-sensor.widget.prefix'))
    ->middleware((array) config('agentdesk-sensor.widget.middleware', []))
    ->group(function (): void {
        Route::post('report', [RelayController::class, 'report'])->name('agentdesk-sensor.widget.report');
        Route::get('config', [RelayController::class, 'config'])->name('agentdesk-sensor.widget.config');
        Route::get('agentdesk-widget.js', [RelayController::class, 'asset'])->name('agentdesk-sensor.widget.asset');
    });
