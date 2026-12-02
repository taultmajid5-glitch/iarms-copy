<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AppStateController;
use App\Http\Controllers\Api\AfsProjectController;
use App\Http\Controllers\Api\RiskRegisterController;
use App\Http\Controllers\Api\GoogleSheetSyncController;
use App\Http\Controllers\Api\EmployeeController;
use App\Http\Controllers\Api\AiController;
use App\Http\Controllers\Api\AuthController;

// Health Check
Route::get('/health', fn() => response()->json(['status' => 'ok', 'framework' => 'Laravel 12', 'timestamp' => now()->toISOString()]));

// App State (Unified State & Settings)
Route::get('/app-state', [AppStateController::class, 'getAppState']);
Route::get('/app-state/status', [AppStateController::class, 'getAppStateStatus']);
Route::post('/app-state', [AppStateController::class, 'saveAppState']);

// Projects
Route::get('/afs-projects', [AfsProjectController::class, 'getProjects']);
Route::post('/afs-projects', [AfsProjectController::class, 'syncProjects']);
Route::post('/save-project', [AfsProjectController::class, 'saveProject']);
Route::post('/delete-project', [AfsProjectController::class, 'deleteProject']);
Route::post('/purge-afs-projects', [AfsProjectController::class, 'purgeProjects']);
Route::post('/reset-afs-projects', [AfsProjectController::class, 'purgeProjects']);

// Risk Register
Route::get('/risk-register', [RiskRegisterController::class, 'getRisks']);
Route::get('/risk-register/live-sheet', [RiskRegisterController::class, 'getLiveSheet']);
Route::post('/risk-register', [RiskRegisterController::class, 'saveRisk']);
Route::delete('/risk-register/{riskNumber}', [RiskRegisterController::class, 'deleteRisk']);

// Google Sheets Sync & GAS Proxy
Route::post('/sync-sheet', [GoogleSheetSyncController::class, 'syncSheet']);
Route::post('/sync-all-server', [GoogleSheetSyncController::class, 'syncAllServer']);
Route::get('/gas-audit-data', [GoogleSheetSyncController::class, 'gasAuditData']);
Route::post('/gas-proxy', [GoogleSheetSyncController::class, 'gasProxy']);

// Master Employees
Route::get('/employees', [EmployeeController::class, 'getEmployees']);
Route::post('/employees/bulk', [EmployeeController::class, 'bulkSave']);
Route::post('/employees/sync-sheet', [EmployeeController::class, 'syncSheet']);

// AI Recommendation Prioritization
Route::post('/ai/prioritize-recommendations', [AiController::class, 'prioritizeRecommendations']);

// Auth & User Password Management (Server-side, independent of GAS)
Route::post('/auth/register', [AuthController::class, 'register']);
Route::post('/auth/resend-password', [AuthController::class, 'resendPassword']);
Route::post('/auth/reset-password-request', [AuthController::class, 'resetPasswordRequest']);
Route::post('/auth/reset-password-verify', [AuthController::class, 'resetPasswordVerify']);
Route::post('/auth/change-password', [AuthController::class, 'changePassword']);
