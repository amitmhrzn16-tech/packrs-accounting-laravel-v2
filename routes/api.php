<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\CompanyController;
use App\Http\Controllers\Api\TransactionController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\StaffController;
use App\Http\Controllers\Api\BankAccountController;
use App\Http\Controllers\Api\SalaryPaymentController;
use App\Http\Controllers\Api\AdvancePaymentController;
use App\Http\Controllers\Api\DailyCashController;
use App\Http\Controllers\Api\CodCashoutController;
use App\Http\Controllers\Api\VendorController;
use App\Http\Controllers\Api\PaymentBalanceController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\ChatController;
use App\Http\Controllers\Api\CommentController;
use App\Http\Controllers\Api\UploadController;
use App\Http\Controllers\Api\DmsSyncController;
use App\Http\Controllers\Api\EntryLogController;
use App\Http\Controllers\Api\IntercompanyController;

Route::prefix('api')->group(function () {

    // ===== PUBLIC ROUTES =====
    Route::post('/auth/login', [AuthController::class, 'login']);
    Route::post('/auth/register', [AuthController::class, 'register']);
    Route::post('/auth/forgot-password', [AuthController::class, 'forgotPassword']);
    Route::post('/auth/reset-password', [AuthController::class, 'resetPassword']);

    // ===== PROTECTED ROUTES =====
    Route::middleware('auth:sanctum')->group(function () {

        // Auth endpoints
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::post('/auth/change-password', [AuthController::class, 'changePassword']);

        // PIN management
        Route::get('/user/pin', [AuthController::class, 'getPin']);
        Route::post('/user/pin/set', [AuthController::class, 'setPin']);
        Route::post('/user/pin/verify', [AuthController::class, 'verifyPin']);
        Route::post('/user/pin/admin-reset', [AuthController::class, 'adminResetPin']);

        // Users (admin)
        Route::get('/users', [UserController::class, 'index']);
        Route::get('/users/{id}', [UserController::class, 'show']);
        Route::put('/users/{id}', [UserController::class, 'update']);
        Route::get('/users/{id}/companies', [UserController::class, 'userCompanies']);

        // Companies
        Route::get('/companies', [CompanyController::class, 'index']);
        Route::post('/companies', [CompanyController::class, 'store']);
        Route::get('/companies/{id}', [CompanyController::class, 'show']);
        Route::put('/companies/{id}', [CompanyController::class, 'update']);

        // Company-scoped routes
        Route::prefix('companies/{companyId}')->group(function () {

            // Transactions
            Route::get('/transactions', [TransactionController::class, 'index']);
            Route::post('/transactions', [TransactionController::class, 'store']);
            Route::put('/transactions/{id}', [TransactionController::class, 'update']);
            Route::delete('/transactions/{id}', [TransactionController::class, 'destroy']);
            Route::post('/transactions/batch-delete', [TransactionController::class, 'batchDelete']);

            // Categories
            Route::get('/categories', [CategoryController::class, 'index']);
            Route::post('/categories', [CategoryController::class, 'store']);

            // Staff
            Route::get('/staff', [StaffController::class, 'index']);
            Route::post('/staff', [StaffController::class, 'store']);
            Route::put('/staff/{id}', [StaffController::class, 'update']);
            Route::delete('/staff/{id}', [StaffController::class, 'destroy']);

            // Bank Accounts
            Route::get('/bank-accounts', [BankAccountController::class, 'index']);
            Route::post('/bank-accounts', [BankAccountController::class, 'store']);
            Route::get('/bank-reconciliation', [BankAccountController::class, 'reconciliation']);
            Route::post('/bank-reconciliation/import', [BankAccountController::class, 'importReconciliation']);

            // Salary Payments
            Route::get('/salary-payments', [SalaryPaymentController::class, 'index']);
            Route::post('/salary-payments', [SalaryPaymentController::class, 'store']);
            Route::get('/payroll-summary', [SalaryPaymentController::class, 'payrollSummary']);

            // Advance Payments
            Route::get('/advance-payments', [AdvancePaymentController::class, 'index']);
            Route::post('/advance-payments', [AdvancePaymentController::class, 'store']);
            Route::post('/advance-payments/{id}/recover', [AdvancePaymentController::class, 'recover']);

            // Daily Cash
            Route::get('/daily-cash', [DailyCashController::class, 'index']);
            Route::post('/daily-cash', [DailyCashController::class, 'store']);
            Route::put('/daily-cash/{id}', [DailyCashController::class, 'update']);

            // COD Cashouts
            Route::get('/cod-cashouts', [CodCashoutController::class, 'index']);
            Route::post('/cod-cashouts', [CodCashoutController::class, 'store']);

            // Vendors
            Route::get('/vendors', [VendorController::class, 'index']);
            Route::post('/vendors', [VendorController::class, 'store']);
            Route::put('/vendors/{id}', [VendorController::class, 'update']);

            // Payment Balances
            Route::get('/payment-balances', [PaymentBalanceController::class, 'index']);
            Route::post('/payment-balances', [PaymentBalanceController::class, 'store']);

            // Reports
            Route::get('/reports', [ReportController::class, 'index']);

            // DMS Sync
            Route::get('/dms-sync/config', [DmsSyncController::class, 'config']);
            Route::put('/dms-sync/config', [DmsSyncController::class, 'updateConfig']);
            Route::get('/dms-sync/logs', [DmsSyncController::class, 'logs']);
            Route::post('/dms-sync/run', [DmsSyncController::class, 'runSync']);

            // Intercompany
            Route::get('/intercompany', [IntercompanyController::class, 'index']);

            // Transaction Comments
            Route::get('/transactions/{transactionId}/comments', [CommentController::class, 'index']);
            Route::post('/transactions/{transactionId}/comments', [CommentController::class, 'store']);
            Route::post('/transactions/comment-counts', [CommentController::class, 'commentCounts']);

            // Entry Logs
            Route::get('/entry-logs', [EntryLogController::class, 'index']);
        });

        // Chat
        Route::get('/chat/conversations', [ChatController::class, 'conversations']);
        Route::get('/chat/dm/{userId}', [ChatController::class, 'dmThread']);
        Route::get('/chat/channel/{companyId}', [ChatController::class, 'channelMessages']);
        Route::post('/chat/channel/{companyId}', [ChatController::class, 'sendChannelMessage']);

        // Upload & Attachments
        Route::post('/upload', [UploadController::class, 'upload']);
        Route::get('/attachments', [UploadController::class, 'attachments']);
    });
});
