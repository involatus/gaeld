<?php

use App\Domains\TachlyIntegration\Http\Controllers\InvoiceLineTypeController;
use App\Domains\TachlyIntegration\Http\Controllers\LedgerImportController;
use App\Domains\TachlyIntegration\Http\Controllers\ProvisionController;
use App\Domains\TachlyIntegration\Http\Controllers\WebhookController;
use Illuminate\Support\Facades\Route;

// Mounted under /internal/tachly by TachlyIntegrationServiceProvider, behind
// VerifyInternalSharedSecret — never under the public /api/v1 surface.

Route::post('/organizations', [ProvisionController::class, 'store']);
Route::post('/organizations/{tachlyClubId}/rotate-token', [ProvisionController::class, 'rotateToken']);
Route::post('/organizations/{tachlyClubId}/send-login-link', [ProvisionController::class, 'sendLoginLink']);
Route::delete('/organizations/{tachlyClubId}', [ProvisionController::class, 'destroy']);
Route::post('/organizations/{tachlyClubId}/invoices/{invoiceId}/apply-discounts', [InvoiceLineTypeController::class, 'applyDiscounts']);
Route::post('/organizations/{tachlyClubId}/accounts', [LedgerImportController::class, 'upsertAccounts']);
Route::post('/organizations/{tachlyClubId}/journal-import', [LedgerImportController::class, 'journalImport']);
Route::post('/organizations/{tachlyClubId}/webhook', [WebhookController::class, 'ensure']);
