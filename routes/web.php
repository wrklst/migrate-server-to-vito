<?php

use App\Http\Controllers\AssistantController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\InventoryController;
use App\Http\Controllers\InventoryPageController;
use App\Http\Controllers\PlanController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\SetupController;
use App\Http\Controllers\StepController;
use Illuminate\Support\Facades\Route;

Route::get('/', DashboardController::class)->name('dashboard');
Route::post('/refresh', [DashboardController::class, 'refresh'])->name('dashboard.refresh');
Route::post('/mode', [DashboardController::class, 'mode'])->name('mode');

Route::get('/inventory', InventoryPageController::class)->name('inventory');

Route::get('/assistant', [AssistantController::class, 'index'])->name('assistant.index');
Route::post('/assistant', [AssistantController::class, 'store'])->name('assistant.store');
Route::get('/assistant/changes', [AssistantController::class, 'changes'])->name('assistant.changes');
Route::get('/assistant/{conversation}', [AssistantController::class, 'show'])->name('assistant.show');
Route::get('/assistant/{conversation}/events', [AssistantController::class, 'events'])->name('assistant.events');
Route::post('/assistant/{conversation}/stop', [AssistantController::class, 'stop'])->name('assistant.stop');
Route::patch('/assistant/{conversation}/permissions', [AssistantController::class, 'permissions'])->name('assistant.permissions');
Route::delete('/assistant/{conversation}', [AssistantController::class, 'destroy'])->name('assistant.destroy');
Route::post('/assistant/prompts/{event}', [AssistantController::class, 'decide'])->name('assistant.answer');

Route::post('/inventory/sync', [InventoryController::class, 'sync'])->name('inventory.sync');
Route::get('/inventory/sync', [InventoryController::class, 'show']);
Route::post('/demo', [InventoryController::class, 'loadDemo'])->name('demo.store');
Route::delete('/demo', [InventoryController::class, 'clearDemo'])->name('demo.destroy');

Route::get('/settings', [SettingsController::class, 'edit'])->name('settings.edit');
Route::post('/settings/{provider}/accounts', [SettingsController::class, 'storeAccount'])->name('settings.accounts.store');
Route::patch('/settings/{provider}/accounts/{account}', [SettingsController::class, 'renameAccount'])->name('settings.accounts.update');
Route::delete('/settings/{provider}/accounts/{account}', [SettingsController::class, 'destroyAccount'])->name('settings.accounts.destroy');
Route::put('/settings/{provider}', [SettingsController::class, 'update'])->name('settings.update');
Route::post('/settings/{provider}/test', [SettingsController::class, 'test'])->name('settings.test');

Route::get('/setup', [SetupController::class, 'index'])->name('setup.index');
Route::post('/setup/{key}/acknowledge', [SetupController::class, 'acknowledge'])->name('setup.acknowledge');
Route::post('/setup/{key}/reopen', [SetupController::class, 'reopen'])->name('setup.reopen');

Route::get('/plan', [PlanController::class, 'show'])->name('plan.show');
Route::post('/plan', [PlanController::class, 'store'])->name('plan.store');
Route::delete('/plan', [PlanController::class, 'destroy'])->name('plan.destroy');

Route::post('/steps/{step}/run', [StepController::class, 'run'])->name('steps.run');
Route::post('/steps/{step}/complete', [StepController::class, 'complete'])->name('steps.complete');
Route::post('/steps/{step}/reopen', [StepController::class, 'reopen'])->name('steps.reopen');
