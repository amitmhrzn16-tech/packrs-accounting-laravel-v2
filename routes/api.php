<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\AdvancePaymentController;
use App\Http\Controllers\Api\AttachmentLibraryController;
use App\Http\Controllers\Api\AttendanceChangeRequestController;
use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BankAccountController;
use App\Http\Controllers\Api\BankMatchController;
use App\Http\Controllers\Api\BankReconciliationController;
use App\Http\Controllers\Api\BankSortController;
use App\Http\Controllers\Api\BillController;
use App\Http\Controllers\Api\BiometricCollectorController;
use App\Http\Controllers\Api\BiometricController;
use App\Http\Controllers\Api\CashoutInvoiceController;
use App\Http\Controllers\Api\CashReconciliationController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\ChatController;
use App\Http\Controllers\Api\CodCashoutController;
use App\Http\Controllers\Api\CommentController;
use App\Http\Controllers\Api\CompanyController;
use App\Http\Controllers\Api\CompanyDashboardController;
use App\Http\Controllers\Api\CompanyModuleController;
use App\Http\Controllers\Api\CompanyRoleController;
use App\Http\Controllers\Api\CompanyUserController;
use App\Http\Controllers\Api\ComplaintController;
use App\Http\Controllers\Api\ContraEntryController;
use App\Http\Controllers\Api\CreditorController;
use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\CustomerPaymentController;
use App\Http\Controllers\Api\DailyCashController;
use App\Http\Controllers\Api\DailyCashPenaltyController;
use App\Http\Controllers\Api\DailyCollectionController;
use App\Http\Controllers\Api\DashboardSnapshotController;
use App\Http\Controllers\Api\DeletedEntriesController;
use App\Http\Controllers\Api\DeliveryAreaController;
use App\Http\Controllers\Api\DmsCodReportController;
use App\Http\Controllers\Api\DmsRiderController;
use App\Http\Controllers\Api\DmsStatusReportController;
use App\Http\Controllers\Api\DmsSyncController;
use App\Http\Controllers\Api\DmsVendorController;
use App\Http\Controllers\Api\DocumentController;
use App\Http\Controllers\Api\EntryLogController;
use App\Http\Controllers\Api\ExchangeOrderController;
use App\Http\Controllers\Api\ExpenseVoucherController;
use App\Http\Controllers\Api\FiscalPeriodController;
use App\Http\Controllers\Api\FixedAssetCategoryController;
use App\Http\Controllers\Api\FixedAssetController;
use App\Http\Controllers\Api\GlBankReconciliationController;
use App\Http\Controllers\Api\GlReportController;
use App\Http\Controllers\Api\HrAnalyticsController;
use App\Http\Controllers\Api\HrOnboardingController;
use App\Http\Controllers\Api\HrReportController;
use App\Http\Controllers\Api\IntegrationController;
use App\Http\Controllers\Api\IntegrationWebhookController;
use App\Http\Controllers\Api\IntercompanyController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\ItemController;
use App\Http\Controllers\Api\JournalEntryController;
use App\Http\Controllers\Api\LabelEntryController;
use App\Http\Controllers\Api\LeaveRequestController;
use App\Http\Controllers\Api\LedgerRebuildController;
use App\Http\Controllers\Api\LiabilityController;
use App\Http\Controllers\Api\LiveLocationController;
use App\Http\Controllers\Api\LogisticsReportController;
use App\Http\Controllers\Api\MarketingCodCashoutController;
use App\Http\Controllers\Api\MarketingFollowUpController;
use App\Http\Controllers\Api\MarketingNewVendorController;
use App\Http\Controllers\Api\MarketingParcelController;
use App\Http\Controllers\Api\MarketingRebateController;
use App\Http\Controllers\Api\MarketingVendorController;
use App\Http\Controllers\Api\MarketingVendorFiguresController;
use App\Http\Controllers\Api\McpConnectionController;
use App\Http\Controllers\Api\McpController;
use App\Http\Controllers\Api\MoneyCheckController;
use App\Http\Controllers\Api\MoneyFeedController;
use App\Http\Controllers\Api\NcmBalanceLinkController;
use App\Http\Controllers\Api\NcmCodTransferController;
use App\Http\Controllers\Api\NcmController;
use App\Http\Controllers\Api\NcmWebhookController;
use App\Http\Controllers\Api\NewVendorController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\OnboardingInboxController;
use App\Http\Controllers\Api\OnlineOrderController;
use App\Http\Controllers\Api\OnlineOrderIntakeController;
use App\Http\Controllers\Api\ParcelForecastController;
use App\Http\Controllers\Api\ParcelSortingController;
use App\Http\Controllers\Api\ParcelTrackingController;
use App\Http\Controllers\Api\PaymentBalanceController;
use App\Http\Controllers\Api\PaymentMethodController;
use App\Http\Controllers\Api\PayrollRunController;
use App\Http\Controllers\Api\PhoneBalanceLinkController;
use App\Http\Controllers\Api\PickupController;
use App\Http\Controllers\Api\PinController;
use App\Http\Controllers\Api\ReadyToInvoiceController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\RiderAlertController;
use App\Http\Controllers\Api\RiderAttendanceController;
use App\Http\Controllers\Api\RiderParcelController;
use App\Http\Controllers\Api\RiderSelfController;
use App\Http\Controllers\Api\SalaryPaymentController;
use App\Http\Controllers\Api\ScheduledPaymentController;
use App\Http\Controllers\Api\SessionController;
use App\Http\Controllers\Api\SlackController;
use App\Http\Controllers\Api\StaffAuthController;
use App\Http\Controllers\Api\StaffController;
use App\Http\Controllers\Api\StockController;
use App\Http\Controllers\Api\SupportSiteController;
use App\Http\Controllers\Api\TransactionController;
use App\Http\Controllers\Api\TwoFactorController;
use App\Http\Controllers\Api\UploadController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\VendorBillController;
use App\Http\Controllers\Api\VendorController;
use App\Http\Controllers\Api\VendorHoldController;
use App\Http\Controllers\Api\VendorMessageController;
use App\Http\Controllers\Api\VendorPaymentController;
use App\Http\Controllers\Api\VendorRebateController;
use App\Http\Controllers\Api\VendorShopApiController;
use App\Http\Controllers\Api\VendorShopDataController;
use App\Http\Controllers\Api\WarehouseController;
use App\Http\Middleware\AuthenticateMcpConnection;
use App\Http\Middleware\BiometricDeviceToken;
use App\Http\Middleware\DashboardTokenMiddleware;
use App\Http\Middleware\MarketingApiTokenMiddleware;
use App\Http\Middleware\MarketingSiteMiddleware;
use App\Http\Middleware\SupportSiteMiddleware;
use App\Http\Middleware\VerifyOnboardingSignature;
use App\Http\Middleware\VerifySlackSignature;
use App\Models\Currency;
use App\Services\Accounting\ChartOfAccountsTemplates;
use Illuminate\Support\Facades\Route;

// ===== PUBLIC ROUTES =====
Route::middleware('throttle:auth')->group(function () {
    Route::post('/auth/login', [AuthController::class, 'login']);
    Route::post('/auth/register', [AuthController::class, 'register']);
    Route::post('/auth/forgot-password', [AuthController::class, 'forgotPassword']);
    Route::post('/auth/reset-password', [AuthController::class, 'resetPassword']);
    Route::post('/auth/staff/login', [StaffAuthController::class, 'login']);
});

// ===== CLAUDE MCP CONNECTOR =====
// One JSON-RPC endpoint Claude connects to as a custom connector. Auth is a
// per-connection token that names a User and a Company; every tool then re-asks
// the ordinary permission questions about that person, so a connector can never
// reach past what its owner can open in the app. It reads (ToolRegistry) and,
// once an admin allows that connector to, adds and approves (WriteTools).
//
// Outside Sanctum by necessity: Claude's servers hold no session, and the
// sanctum group ends in a 2FA check that reads one.
Route::middleware([AuthenticateMcpConnection::class, 'throttle:mcp'])
    ->post('/mcp', McpController::class)
    ->name('mcp');
// The same endpoint under a company's own address, because Claude adds one
// address only once. The name in it is a label: the token says whose books.
Route::middleware([AuthenticateMcpConnection::class, 'throttle:mcp'])
    ->post('/mcp/{books}', McpController::class)
    ->where('books', '[a-z0-9-]+')
    ->name('mcp.books');

// ===== SLACK (IN) =====
// The slash command and button presses. Signed by Slack with the app's
// Signing Secret; no session, no token. Who is acting is the Slack user's
// linked app account (SlackIdentity), and every read and write re-asks that
// person's own permissions — see App\Slack\SlackBridge.
Route::middleware([VerifySlackSignature::class, 'throttle:slack'])->group(function () {
    Route::post('/slack/commands', [SlackController::class, 'command'])->name('slack.commands');
    Route::post('/slack/interactions', [SlackController::class, 'interaction'])->name('slack.interactions');
});

// ===== PAYMENT MAILS (IN) =====
// A script in the company's own mailbox sends Fonepay's and CorporatePAY's
// mails here. No session: its key says whose they are, and it can do nothing
// else. They are evidence for the money check, and write no entry. A statement
// CorporatePAY mailed goes where an upload on Bank Reconciliation would.
Route::middleware('throttle:60,1')->post('/payment-mails', [MoneyFeedController::class, 'receive'])->name('payment-mails');
Route::middleware('throttle:60,1')->post('/payment-mails/statements', [MoneyFeedController::class, 'statements'])->name('payment-mails.statements');

// ===== MASTER DASHBOARD SNAPSHOT =====
// Bearer-token-protected read-only endpoint consumed by the Master Dashboard.
// Bypasses Sanctum + 2FA — auth is via a static shared secret in DASHBOARD_TOKEN
// and tenant binding via ?company_id= or DASHBOARD_DEFAULT_COMPANY_ID env.
Route::middleware([DashboardTokenMiddleware::class, 'throttle:api-read'])
    ->get('/dashboard/snapshot', DashboardSnapshotController::class)
    ->name('dashboard.snapshot');

// ===== VENDOR SHOP API =====
// The endpoints a vendor's own shop system calls to reconcile its money with
// ours. Auth is the IntegrationConnection's inbound_secret as a Bearer token,
// scoped to a single vendor — see VendorShopApiController.
//
// Endpoint names are fixed by the client the shop system already ships; they
// are not ours to tidy. Outside Sanctum by necessity: a shop cannot log in.
Route::prefix('vendor-shop')->middleware('throttle:api-read')->group(function () {
    Route::get('/get_user_details_by_access_token', [VendorShopApiController::class, 'verify']);
    Route::get('/get_payment_statements', [VendorShopApiController::class, 'paymentStatements']);
    Route::get('/get_payment_statement/{reference}', [VendorShopApiController::class, 'paymentStatement'])
        ->where('reference', '.*');
    // Beyond the shop client's current contract: the reconciliation a shop
    // can't do alone, and the exchanges that explain a parcel going back out.
    Route::get('/get_exchange_orders', [VendorShopApiController::class, 'exchangeOrders']);
    Route::get('/get_cod_cashouts', [VendorShopApiController::class, 'codCashouts']);
    Route::get('/get_daily_summary', [VendorShopApiController::class, 'dailySummary']);
    Route::get('/get_order_reconciliation', [VendorShopApiController::class, 'orderReconciliation']);
});

// Pairing: the other system exchanges a one-time link for its credentials.
// Unauthenticated by necessity — the link IS the credential — so it is throttled
// hard and single-use.
Route::prefix('vendor-shop')->middleware('throttle:6,1')->group(function () {
    Route::post('/claim/{token}', [VendorShopApiController::class, 'claimSetup'])
        ->where('token', '[A-Za-z0-9]+');
});

// Inbound: the shop tells us about its own orders. Reference data only — see
// VendorShopApiController::receiveOrders. Separate throttle because this is the
// one write path a shop has.
Route::prefix('vendor-shop')->middleware('throttle:api-write')->group(function () {
    Route::post('/orders', [VendorShopApiController::class, 'receiveOrders']);
});

// ===== MARKETING SITE — COD CASHOUT LOOKUP =====
// Bearer-token-protected read-only endpoint for an external marketing site to
// reconcile COD cashouts by vendor name + phone number. Auth via a dedicated
// MARKETING_API_TOKEN; company bound via ?company_id= or
// MARKETING_API_DEFAULT_COMPANY_ID. Requires ?vendor_name= and ?phone=.
Route::middleware([MarketingApiTokenMiddleware::class, 'throttle:api-read'])
    ->get('/marketing/cod-cashouts', [MarketingCodCashoutController::class, 'lookup'])
    ->name('marketing.cod-cashouts');

// Each vendor's parcels and COD over the last month, as totals. The same token,
// or the secret the cash-outs go to marketing with.
Route::middleware([MarketingSiteMiddleware::class, 'throttle:api-read'])
    ->get('/marketing/vendor-figures', MarketingVendorFiguresController::class)
    ->name('marketing.vendor-figures');

// Who stopped sending and who sends less, and the vendors' monthly rebates. Marketing
// sets the same rebate amounts that accounting's own page sets; approving stays here.
Route::middleware([MarketingSiteMiddleware::class, 'throttle:api-read'])->prefix('marketing')->group(function () {
    Route::get('/vendor-activity', [MarketingRebateController::class, 'activity'])->name('marketing.vendor-activity');
    Route::get('/rebates', [MarketingRebateController::class, 'index'])->name('marketing.rebates');

    // One parcel with its log and comments, a vendor's parcels, COD and months. The first two ask the DMS live.
    Route::get('/parcels', [MarketingParcelController::class, 'index'])->name('marketing.parcels');
    Route::get('/parcels/{number}', [MarketingParcelController::class, 'show'])->where('number', '[A-Za-z0-9]{4,20}')->name('marketing.parcels.show');
    Route::get('/vendor-cod', [MarketingParcelController::class, 'cod'])->name('marketing.vendor-cod');
    Route::get('/vendor-months', [MarketingParcelController::class, 'months'])->name('marketing.vendor-months');
});
Route::middleware([MarketingSiteMiddleware::class, 'throttle:api-write'])->prefix('marketing/rebates')->group(function () {
    Route::put('/amounts', [MarketingRebateController::class, 'amounts']);
    Route::put('/vendor', [MarketingRebateController::class, 'vendor']);
    Route::put('/vendors', [MarketingRebateController::class, 'vendors']);
});

// The support system reads each vendor's parcels, COD and WhatsApp problems, and
// where a parcel is, with a key an admin makes under Settings, Claude. Reads only.
Route::middleware([SupportSiteMiddleware::class, 'throttle:api-read'])->prefix('support')->group(function () {
    Route::get('/vendors', [SupportSiteController::class, 'vendors'])->name('support.vendors');
    Route::get('/parcels', [SupportSiteController::class, 'parcels'])->name('support.parcels');
});

// Follow-ups to vendors that stopped or send less. Marketing says who and when; the words,
// the number, "stop" and Practice/Test/Live are decided here.
Route::middleware([MarketingSiteMiddleware::class, 'throttle:api-write'])->prefix('marketing/follow-ups')->group(function () {
    Route::get('/', [MarketingFollowUpController::class, 'setup']);
    Route::post('/', [MarketingFollowUpController::class, 'send']);
    Route::post('/results', [MarketingFollowUpController::class, 'results']);
});

// Inbound: upsert marketing clients into accounting as vendors (default
// company), deduped by normalized phone. Same MARKETING_API_TOKEN credential.
Route::middleware([MarketingApiTokenMiddleware::class, 'throttle:api-write'])
    ->post('/marketing/vendors', [MarketingVendorController::class, 'upsert'])
    ->name('marketing.vendors.upsert');

// A vendor typed once in marketing and approved there: made here and in the DMS
// by vendors:make-new, when a company admin has switched that on. The same token
// or secret as the figures.
Route::middleware([MarketingSiteMiddleware::class, 'throttle:api-write'])->prefix('marketing/new-vendors')->group(function () {
    Route::get('/setup', [MarketingNewVendorController::class, 'setup']);
    Route::post('/check', [MarketingNewVendorController::class, 'check']);
    Route::post('/', [MarketingNewVendorController::class, 'store']);
    Route::get('/{ref}', [MarketingNewVendorController::class, 'show']);
    Route::post('/{ref}/again', [MarketingNewVendorController::class, 'again']);
    Route::post('/{ref}/kyc', [MarketingNewVendorController::class, 'kyc']);
});

// ===== WHATSAPP MESSAGES FROM WHATCHIMP =====
// What vendors write (in) and what the team answers (out). WhatChimp signs
// nothing, so the per-company secret in the path is the credential. A busy
// minute of chats comes from one address, hence its own limit.
Route::middleware('throttle:600,1')
    ->post('/vendor-messages/whatchimp/{secret}/{way}', [VendorMessageController::class, 'webhook'])
    ->whereIn('way', ['in', 'out']);

// ===== A VENDOR'S OWN PICKUP PAGE =====
// "Yes, morning" without signing in. The key in the address is the credential,
// and all it opens is that vendor's name and today's answer.
Route::middleware('throttle:30,1')->group(function () {
    Route::get('/pickup-answer/{key}', [PickupController::class, 'show'])->where('key', '[A-Za-z0-9]{24}');
    Route::post('/pickup-answer/{key}', [PickupController::class, 'shopAnswer'])->where('key', '[A-Za-z0-9]{24}');
});

// ===== NCM DELIVERY-STATUS WEBHOOK =====
// NCM publishes no bulk order-list endpoint, so order state arrives by callback
// instead of being pulled. Unauthenticated by design at the middleware layer —
// NCM sends no signature or header (its own reference handler accepts anything)
// — so the per-company secret in the path IS the credential. Rate-limited, and
// deliberately outside auth:sanctum: NCM has no session.
Route::middleware('throttle:api-write')
    ->post('/ncm/webhook/{secret}', [NcmWebhookController::class, 'handle'])
    ->name('ncm.webhook');

// The NCM balance for a phone widget. A widget cannot sign in, so the secret in
// the path is the whole proof, and all it opens is the last stored totals.
Route::middleware('throttle:30,1')
    ->get('/ncm/balance/{secret}', [NcmBalanceLinkController::class, 'read'])
    ->name('ncm.balance');

// Tracking by mobile number, asked by the website's server with its key in the
// Authorization header, out of the logs. The website limits each visitor.
Route::middleware('throttle:120,1')
    ->post('/parcel-tracking', [ParcelTrackingController::class, 'find'])
    ->name('parcel-tracking');

// The account balances for a phone widget, on the same terms, but the secret
// comes in a header, out of the logs. It only reads, and it stops with its
// owner's own access. With no secret it answers made-up figures.
Route::middleware('throttle:30,1')
    ->get('/phone/balances', [PhoneBalanceLinkController::class, 'read'])
    ->name('phone.balances');

// Profit, expenses, pending vouchers and advances, by the same link.
Route::middleware('throttle:30,1')
    ->get('/phone/money', [PhoneBalanceLinkController::class, 'money'])
    ->name('phone.money');

// Inbound webhook for a generic company integration. Same reasoning as the NCM
// one above — the caller is a server with no session, so the per-connection
// secret in the path identifies it and an HMAC signature (when the connection
// has a signing key) proves it. The company is read off the resolved
// connection, never off the payload.
Route::middleware('throttle:api-write')
    ->post('/integrations/{secret}/webhook', [IntegrationWebhookController::class, 'handle'])
    ->name('integrations.webhook');

// ===== JOINING FORMS FROM THE ONBOARDING SYSTEM =====
// A server with no session. What proves it is the signature over the whole
// request, made with the key that company's admin handed over. What arrives
// waits for a person: nothing here makes a staff member.
Route::prefix('hr-onboarding/{connection}/forms/{externalId}')
    ->where(['connection' => '[0-9a-f-]{36}', 'externalId' => '[A-Za-z0-9-]{1,64}', 'kind' => '[a-z_]{1,40}'])
    ->middleware(['throttle:120,1', VerifyOnboardingSignature::class])
    ->group(function () {
        Route::post('/files/{kind}', [OnboardingInboxController::class, 'file']);
        Route::post('/', [OnboardingInboxController::class, 'store']);
    });

// ===== PRIVATE ATTACHMENT DOWNLOAD =====
// Serves a private-disk attachment via a short-lived signed URL. The signature
// is the capability (granted only to callers who could list the attachment),
// so no session/token is needed — the browser can open it directly, including
// in the APK. Lives under /api so the SPA catch-all (/{any}) can't swallow it
// the way it swallows /storage paths.
Route::middleware('signed')
    ->get('/files/{attachment}', [UploadController::class, 'download'])
    ->name('attachments.download')
    // A page left open can hold a link to a file deleted since, such as an
    // exchange photo past its seven days.
    ->missing(fn () => response('This file has been deleted. Refresh the page to see what is still there.', 404)
        ->header('Content-Type', 'text/plain; charset=utf-8'));

// ===== FINGERPRINT PUNCH COLLECTOR =====
// The office punch collector, authenticated by its own device token (added in
// HR > Fingerprint Punches). No user session, so no CSRF and no 2FA.
Route::prefix('biometric')
    ->middleware([BiometricDeviceToken::class, 'throttle:biometric'])
    ->group(function () {
        Route::post('/sync', [BiometricCollectorController::class, 'sync']);
        Route::post('/punches/{id}/media', [BiometricCollectorController::class, 'media']);
    });

// ===== ONLINE ORDERS (IN) =====
// The shop's own Google account hands in its order sheet and Fonepay mails.
// Outside Sanctum by necessity: a script on a timer holds no session. The
// token names one company, and is made and withdrawn on the Online Orders page.
Route::post('/online-orders/intake', OnlineOrderIntakeController::class)
    ->middleware('throttle:30,1')
    ->name('online-orders.intake');

// ===== RIDER (Staff guard) ROUTES =====
// auth.staff.token lets native riders authenticate with a Bearer token; web
// riders keep using the staff session cookie. auth:staff then enforces auth.
Route::middleware(['auth.staff.token', 'auth:staff'])->group(function () {
    Route::get('/auth/staff/me', [StaffAuthController::class, 'me']);
    Route::post('/auth/staff/logout', [StaffAuthController::class, 'logout']);
    Route::post('/auth/staff/change-password', [StaffAuthController::class, 'changePassword'])
        ->middleware('throttle:auth');

    Route::get('/rider/daily-collections', [DailyCollectionController::class, 'riderIndex']);
    Route::post('/rider/daily-collections', [DailyCollectionController::class, 'riderStore']);
    Route::get('/rider/leave-requests', [LeaveRequestController::class, 'riderIndex']);
    Route::post('/rider/leave-requests', [LeaveRequestController::class, 'riderStore']);
    // Who to ring before setting off: the rider's own parcels for today.
    Route::get('/rider/call-list', [ParcelSortingController::class, 'riderCallList']);
    Route::post('/rider/call-list/{id}', [ParcelSortingController::class, 'riderCall']);
    // Which vendors to pick up from today, and what came back.
    Route::get('/rider/pickups', [PickupController::class, 'riderIndex']);
    Route::put('/rider/pickups/{id}', [PickupController::class, 'riderUpdate'])->middleware('throttle:api-write');
    // The rider's own parcels by date, their month, and what a collection should come to.
    Route::get('/rider/parcels', [RiderParcelController::class, 'index']);
    Route::get('/rider/summary', [RiderParcelController::class, 'summary']);
    Route::get('/rider/missed-days', [RiderParcelController::class, 'missedDays']);

    // What the rider should know now. Phone notifications go out with the location posts below.
    Route::get('/rider/alerts', [RiderAlertController::class, 'index']);
    Route::post('/rider/alerts/read', [RiderAlertController::class, 'read']);
    Route::get('/rider/collection-figures', [RiderParcelController::class, 'collection']);
    Route::post('/rider/dms-check', [RiderParcelController::class, 'checkAgain'])->middleware('throttle:api-write');
    Route::get('/rider/complaints', [ComplaintController::class, 'riderIndex']);
    Route::post('/rider/complaints', [ComplaintController::class, 'riderStore']);
    Route::get('/rider/exchange-orders', [ExchangeOrderController::class, 'riderIndex']);
    Route::post('/rider/exchange-orders', [ExchangeOrderController::class, 'riderStore']);
    Route::get('/rider/vendors', [ExchangeOrderController::class, 'riderVendors']);
    // Expense vouchers: the rider asks, an admin approves, and the approval is
    // what posts the expense. The presets endpoint is what lets the request
    // form offer the company's own particulars instead of free text.
    Route::get('/rider/expense-voucher-presets', [ExpenseVoucherController::class, 'riderPresets']);
    Route::get('/rider/expense-vouchers', [ExpenseVoucherController::class, 'riderIndex']);
    Route::post('/rider/expense-vouchers', [ExpenseVoucherController::class, 'riderStore']);

    // Rider-self read-only views of admin-recorded entries.
    Route::get('/rider/daily-cash', [RiderSelfController::class, 'dailyCash']);
    Route::get('/rider/salary-payments', [RiderSelfController::class, 'salaryPayments']);
    Route::get('/rider/advance-payments', [RiderSelfController::class, 'advances']);
    Route::get('/rider/attendance', [AttendanceController::class, 'riderIndex']);

    // Rider live GPS tracking. Check-in opens the shift and starts the app
    // streaming fixes; check-out closes it. Fixes accumulate distance onto the
    // day's row and are ignored once checked out.
    Route::get('/rider/attendance/today', [RiderAttendanceController::class, 'today']);
    Route::post('/rider/attendance/check-in', [RiderAttendanceController::class, 'checkIn']);
    Route::post('/rider/attendance/check-out', [RiderAttendanceController::class, 'checkOut']);
    Route::post('/rider/attendance/location', [RiderAttendanceController::class, 'ping']);

    // Riders attach proof (cash-count photos, deposit slips) when submitting
    // daily collections + leave requests. These use DISTINCT /rider/* paths:
    // the User-only /upload and /attachments routes (auth:sanctum, sanctum.user)
    // are registered later and would otherwise shadow these, 401-ing staff
    // tokens. Same controller — UploadController::resolveActor() handles staff.
    Route::post('/rider/upload', [UploadController::class, 'upload'])->middleware('throttle:api-write');
    Route::get('/rider/attachments', [UploadController::class, 'attachments'])->middleware('throttle:api-read');
    Route::delete('/rider/attachments/{id}', [UploadController::class, 'destroy'])->middleware('throttle:api-write');
});

// ===== PROTECTED ROUTES =====
// sanctum.user rejects any non-User token (e.g. a rider's Staff token) so these
// admin/accountant routes only ever see a real User.
Route::middleware(['auth:sanctum', 'sanctum.user'])->group(function () {

    // Auth
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::post('/auth/change-password', [AuthController::class, 'changePassword'])
        ->middleware('throttle:auth');

    // Two-Factor Authentication
    Route::prefix('auth/2fa')->middleware('throttle:auth')->group(function () {
        Route::post('/enable', [TwoFactorController::class, 'enable']);
        Route::post('/confirm', [TwoFactorController::class, 'confirm']);
        Route::post('/disable', [TwoFactorController::class, 'disable']);
        Route::post('/recovery-codes/regenerate', [TwoFactorController::class, 'regenerateRecoveryCodes']);
    });

    // Sessions / device management
    Route::get('/auth/sessions', [SessionController::class, 'index']);
    Route::delete('/auth/sessions/others', [SessionController::class, 'revokeOthers']);
    Route::delete('/auth/sessions/{id}', [SessionController::class, 'revoke']);

    // All other protected routes require 2FA if user has it enabled
    Route::middleware('2fa')->group(function () {

        // PIN
        Route::get('/user/pin', [PinController::class, 'status']);
        Route::post('/user/pin/set', [PinController::class, 'set']);
        Route::post('/user/pin/verify', [PinController::class, 'verify'])->middleware('throttle:pin');
        Route::post('/user/pin/admin-reset', [PinController::class, 'adminReset']);

        // The private link a phone widget reads balances from. One a person.
        Route::get('/user/phone-link', [PhoneBalanceLinkController::class, 'show'])->middleware('throttle:api-read');
        Route::post('/user/phone-link', [PhoneBalanceLinkController::class, 'issue'])->middleware('throttle:pin');
        Route::put('/user/phone-link', [PhoneBalanceLinkController::class, 'update'])->middleware('throttle:pin');

        // Notifications
        Route::get('/notifications/comments', [NotificationController::class, 'comments']);

        // Users (admin)
        Route::get('/users', [UserController::class, 'index'])->middleware('throttle:api-read');
        Route::post('/users', [UserController::class, 'store'])->middleware('throttle:api-write');
        Route::get('/users/{id}', [UserController::class, 'show'])->middleware('throttle:api-read');
        Route::put('/users/{id}', [UserController::class, 'update'])->middleware('throttle:api-write');
        Route::delete('/users/{id}', [UserController::class, 'destroy'])->middleware('throttle:api-write');
        Route::get('/users/{id}/companies', [UserController::class, 'userCompanies'])->middleware('throttle:api-read');

        // Currencies (for company creation / settings dropdowns)
        Route::get('/currencies', function () {
            return Currency::select('id', 'code', 'name')->orderBy('code')->get();
        })->middleware('throttle:api-read');

        // Chart of Accounts templates (for company creation)
        Route::get('/coa-templates', function () {
            $labels = [
                'service' => 'Service business',
                'retail' => 'Retail / trading',
                'clothing' => 'Clothing / fashion retail',
                'manufacturing' => 'Manufacturing',
                'logistics' => 'Logistics / courier',
                'personal' => 'Personal / individual',
                'blank' => 'Blank (minimal)',
            ];

            return collect(ChartOfAccountsTemplates::TEMPLATES)->map(
                fn ($key) => ['key' => $key, 'label' => $labels[$key] ?? $key]
            )->values();
        })->middleware('throttle:api-read');

        // Companies (global)
        Route::get('/companies', [CompanyController::class, 'index'])->middleware('throttle:api-read');
        Route::post('/companies', [CompanyController::class, 'store'])->middleware('throttle:api-write');
        Route::get('/companies/{id}', [CompanyController::class, 'show'])->middleware('throttle:api-read');
        Route::get('/companies/{id}/stats', [CompanyController::class, 'stats'])->middleware('throttle:api-read');
        // Which dashboard sections this company gets, and the chart-of-accounts
        // figures behind them. Not feature-gated: it returns the section list
        // itself, which every company needs to render anything at all.
        Route::get('/companies/{companyId}/dashboard', CompanyDashboardController::class)
            ->middleware('throttle:api-read');
        Route::get('/companies/{id}/chart-data', [CompanyController::class, 'chartData'])->middleware('throttle:api-read');
        Route::get('/companies/{id}/cash-flow-forecast', [CompanyController::class, 'cashFlowForecast'])->middleware('throttle:api-read');
        Route::put('/companies/{id}', [CompanyController::class, 'update'])->middleware('throttle:api-write');
        Route::post('/companies/{id}/integrations/slack/test', [CompanyController::class, 'testSlack'])->middleware('throttle:api-write');

        // Company-scoped routes — all protected by company.access middleware.
        // role.cap is the safety net that enforces the company role's action
        // cap (CompanyFeature::ROLE_ACTIONS) on every write, so a viewer can
        // never POST/PUT/DELETE even on routes that don't declare feature:X,Y.
        Route::prefix('companies/{companyId}')->middleware(['company.access', 'role.cap'])->group(function () {

            /*
             | Claude connectors, issued from the browser.
             |
             | Not feature-gated. A connector carries the access of the person
             | it names and not one permission more, so requiring an extra
             | grant to be handed your own access in another shape would gate
             | nothing — see McpConnectionController.
             */
            /*
             | The role cap is lifted on both writes, not re-declared.
             |
             | It is applied by the group above, so adding `role.cap:view` here
             | only ran it twice: the group's copy still infers `add` from the
             | verb, and a viewer holds `view` alone.
             |
             | The cap exists to stop a lesser role writing the COMPANY's data.
             | Neither of these does: issuing a connector mints a credential
             | that carries the caller's own access and not one permission
             | more, and revoking one ends a credential that was already
             | theirs. Letting the verb speak refused an accountant the right to
             | revoke their own token — which is backwards, because ending your
             | own credential is a thing nobody should have to ask an admin for,
             | least of all in a hurry.
             |
             | `company.access` still applies, and the controller takes the user
             | from the session, so what is reachable here is only ever the
             | caller's own.
             |
             | A POST, not a DELETE: nothing is deleted. `is_active` goes false
             | and the row stays, so a revoked connector is still on the list
             | and still says when it was last used.
             */
            /*
             | Slack, from the app's side: a one-time code to link your own
             | Slack user, whether you are linked, and the log of what Slack
             | has done. Your own link only — like the connector routes above,
             | nothing here reaches past the caller, so the role cap is lifted
             | on the writes.
             */
            Route::post('/integrations/slack/link-code', [SlackController::class, 'linkCode'])
                ->withoutMiddleware('role.cap')
                ->middleware('throttle:api-write');
            Route::put('/integrations/slack/signing-secret', [SlackController::class, 'saveSigningSecret'])
                ->middleware('throttle:api-write');
            Route::get('/integrations/slack/me', [SlackController::class, 'me'])
                ->middleware('throttle:api-read');
            Route::post('/integrations/slack/me/unlink', [SlackController::class, 'unlink'])
                ->withoutMiddleware('role.cap')
                ->middleware('throttle:api-write');
            Route::get('/integrations/slack/actions', [SlackController::class, 'actions'])
                ->middleware('throttle:api-read');

            // The DMS status report to Slack. Admins only, checked in the
            // controller because the role cap would let an accountant write.
            Route::get('/integrations/dms-status-report', [DmsStatusReportController::class, 'show'])
                ->middleware('throttle:api-read');
            Route::put('/integrations/dms-status-report', [DmsStatusReportController::class, 'update'])
                ->middleware('throttle:api-write');
            Route::post('/integrations/dms-status-report/check', [DmsStatusReportController::class, 'check'])
                ->middleware('throttle:api-write');
            Route::post('/integrations/dms-status-report/send', [DmsStatusReportController::class, 'send'])
                ->middleware('throttle:api-write');

            // WhatsApp and SMS to vendors. Admins only, checked in the
            // controller for the same reason.
            Route::prefix('/integrations/vendor-messages')->group(function () {
                Route::get('/', [VendorMessageController::class, 'show'])->middleware('throttle:api-read');
                Route::put('/', [VendorMessageController::class, 'update'])->middleware('throttle:api-write');
                Route::post('/check', [VendorMessageController::class, 'check'])->middleware('throttle:api-write');
                Route::post('/phones', [VendorMessageController::class, 'phones'])->middleware('throttle:3,1');
                Route::post('/try', [VendorMessageController::class, 'try'])->middleware('throttle:api-write');
                Route::post('/test', [VendorMessageController::class, 'test'])->middleware('throttle:6,1');
                Route::post('/chats/{chatId}/done', [VendorMessageController::class, 'done'])->middleware('throttle:api-write');
            });

            Route::get('/mcp-connections', [McpConnectionController::class, 'index'])
                ->middleware('throttle:api-read');
            Route::post('/mcp-connections', [McpConnectionController::class, 'store'])
                ->withoutMiddleware('role.cap')
                ->middleware('throttle:api-write');
            Route::post('/mcp-connections/{id}/revoke', [McpConnectionController::class, 'revoke'])
                ->withoutMiddleware('role.cap')
                ->middleware('throttle:api-write');
            // Turning writing on is refused to anybody but an admin in the
            // controller; turning it off on your own connector is not a write
            // of the company's data, so the cap is lifted here too.
            Route::post('/mcp-connections/{id}/writing', [McpConnectionController::class, 'writing'])
                ->withoutMiddleware('role.cap')
                ->middleware('throttle:api-write');

            // === Accounting / General Ledger ===
            Route::middleware('throttle:api-read')->group(function () {
                Route::get('/attachments/library', [AttachmentLibraryController::class, 'index']);
                // Exchange orders: riders log them in the field, the office verifies.
                Route::get('/exchange-orders', [ExchangeOrderController::class, 'index'])
                    ->middleware('feature:exchange_orders,view');
                Route::get('/exchange-orders/filters', [ExchangeOrderController::class, 'filterOptions'])
                    ->middleware('feature:exchange_orders,view');
                Route::get('/exchange-orders/photo-count', [ExchangeOrderController::class, 'photoCount'])
                    ->middleware('feature:exchange_orders,view');
                // Verify/reject history. Registered above any /{id} route so
                // "log" is never swallowed as an entry id.
                Route::get('/exchange-orders/log', [ExchangeOrderController::class, 'decisionLog'])
                    ->middleware('feature:exchange_orders,view');
                Route::get('/accounts', [AccountController::class, 'index'])->middleware('feature:general_ledger,view');
                Route::get('/accounts/tree', [AccountController::class, 'tree'])->middleware('feature:general_ledger,view');
                Route::get('/accounts/{accountId}', [AccountController::class, 'show']);
                Route::get('/fiscal-years', [FiscalPeriodController::class, 'years']);
                Route::get('/journal-entries', [JournalEntryController::class, 'index'])->middleware('feature:general_ledger,view');
                Route::get('/journal-entries/{entryId}', [JournalEntryController::class, 'show'])->middleware('feature:general_ledger,view');
                Route::get('/reports/trial-balance', [GlReportController::class, 'trialBalance'])->middleware('feature:general_ledger,view');
                Route::get('/reports/income-statement', [GlReportController::class, 'incomeStatement']);
                Route::get('/reports/balance-sheet', [GlReportController::class, 'balanceSheet']);
                Route::get('/reports/cash-flow', [GlReportController::class, 'cashFlow']);
                Route::get('/reports/vat-return', [GlReportController::class, 'vatReturn']);
                Route::get('/reports/sales-book', [GlReportController::class, 'salesBook']);
                Route::get('/reports/purchase-book', [GlReportController::class, 'purchaseBook']);
                Route::get('/reports/ledger/{accountId}', [GlReportController::class, 'ledger'])->middleware('feature:general_ledger,view');
            });
            Route::middleware('throttle:api-write')->group(function () {
                Route::post('/accounts', [AccountController::class, 'store']);
                Route::put('/accounts/{accountId}', [AccountController::class, 'update']);
                Route::delete('/accounts/{accountId}', [AccountController::class, 'destroy']);
                Route::post('/fiscal-years', [FiscalPeriodController::class, 'storeYear']);
                Route::post('/fiscal-periods/{periodId}/lock', [FiscalPeriodController::class, 'lock']);
                Route::post('/fiscal-periods/{periodId}/unlock', [FiscalPeriodController::class, 'unlock']);
                Route::post('/journal-entries', [JournalEntryController::class, 'store'])->middleware('feature:general_ledger,add');
                Route::post('/journal-entries/{entryId}/post', [JournalEntryController::class, 'post'])->middleware('feature:general_ledger,approve');
                Route::post('/journal-entries/{entryId}/reverse', [JournalEntryController::class, 'reverse'])->middleware('feature:general_ledger,approve');
                // Converts the company's own records into journal entries.
                // Posts to the books, so it sits behind approve and checks
                // gl.journal.post inside as well.
                Route::post('/accounting/rebuild-ledger', LedgerRebuildController::class)->middleware('feature:general_ledger,approve');
            });

            // === Module subscription management ===
            Route::get('/modules', [CompanyModuleController::class, 'index'])->middleware('throttle:api-read');
            Route::put('/modules/{moduleKey}', [CompanyModuleController::class, 'update'])->middleware('throttle:api-write');

            // === Per-user permissions (super_admin only) ===
            Route::get('/company-users', [CompanyUserController::class, 'index'])->middleware('throttle:api-read');
            Route::get('/company-users/candidates', [CompanyUserController::class, 'candidates'])->middleware('throttle:api-read');
            Route::get('/my-features', [CompanyUserController::class, 'myFeatures'])->middleware('throttle:api-read');
            Route::post('/company-users', [CompanyUserController::class, 'store'])->middleware('throttle:api-write');
            Route::put('/company-users/{userId}', [CompanyUserController::class, 'update'])->middleware('throttle:api-write');
            Route::post('/company-users/{userId}/apply-role-defaults', [CompanyUserController::class, 'applyRoleDefaults'])->middleware('throttle:api-write');
            Route::delete('/company-users/{userId}', [CompanyUserController::class, 'destroy'])->middleware('throttle:api-write');

            Route::get('/company-roles', [CompanyRoleController::class, 'index'])->middleware('throttle:api-read');
            Route::post('/company-roles', [CompanyRoleController::class, 'store'])->middleware('throttle:api-write');
            Route::put('/company-roles/{id}', [CompanyRoleController::class, 'update'])->middleware('throttle:api-write');
            Route::delete('/company-roles/{id}', [CompanyRoleController::class, 'destroy'])->middleware('throttle:api-write');

            // === Legacy: always-available (transactions, categories, chat/comments, DMS, entry logs) ===
            Route::middleware('throttle:api-read')->group(function () {
                Route::get('/transactions', [TransactionController::class, 'index']);
                // Online sales read from the shop's sheet and Fonepay mails, and the COD the courier still owes.
                Route::get('/online-orders', [OnlineOrderController::class, 'index'])->middleware('feature:online_orders,view');
                Route::get('/categories', [CategoryController::class, 'index']);
                Route::get('/categories/meta', [CategoryController::class, 'meta']);
                // The catalogue of delivery systems, read before the form
                // renders so choosing one can fill in its paths.
                Route::get('/dms-sync/providers', [DmsSyncController::class, 'providers'])->middleware('feature:dms_sync,view');
                Route::get('/dms-sync/config', [DmsSyncController::class, 'config'])->middleware('feature:dms_sync,view');
                Route::get('/dms-sync/logs', [DmsSyncController::class, 'logs'])->middleware('feature:dms_sync,view');
                // Vendor/package detail. Reads are served from stored rows, so
                // none of these touches the DMS host.
                // How much COD is still out there, and in which of the two
                // states it can be in — the shop's own question, not a page of
                // parcels to add up by hand.
                Route::get('/dms-sync/cod-position', [DmsVendorController::class, 'codPosition'])->middleware('feature:dms_sync,view');
                Route::get('/dms-sync/packages', [DmsVendorController::class, 'packages'])->middleware('feature:dms_sync,view');
                Route::get('/dms-sync/parcel-status', [DmsVendorController::class, 'parcelStatus'])->middleware('feature:dms_sync,view');
                Route::get('/dms-sync/packages/{packageNumber}', [DmsVendorController::class, 'package'])->middleware('feature:dms_sync,view');
                // Export before the generic read routes so it is never read
                // as something else, the lesson from /codExport.
                Route::get('/dms-sync/cod-report/export', [DmsCodReportController::class, 'export'])->middleware('feature:dms_cod_report,view');
                Route::get('/dms-sync/cod-report', [DmsCodReportController::class, 'index'])->middleware('feature:dms_cod_report,view');
                Route::get('/dms-sync/vendors', [DmsVendorController::class, 'vendors'])->middleware('feature:dms_sync|dms_cod_report,view');
                Route::get('/dms-sync/vendors/{vendorAccountId}/statement', [DmsVendorController::class, 'statement'])->middleware('feature:dms_sync,view');
                // Which rider has which parcel, and each rider's day against
                // what they handed in. Stored rows only.
                Route::get('/dms-sync/rider-settlements', [DmsRiderController::class, 'settlements'])->middleware('feature:rider_cod_check,view');
                Route::get('/dms-sync/rider-settlements/month', [DmsRiderController::class, 'month'])->middleware('feature:rider_cod_check,view');
                // New parcels sorted to riders by area. Stored rows only.
                Route::get('/parcel-sorting', [ParcelSortingController::class, 'index'])->middleware('feature:parcel_sorting,view');
                // Vendor pickups: today's answers and riders, and who goes where.
                Route::get('/pickups', [PickupController::class, 'index'])->middleware('feature:pickups,view');
                Route::get('/pickups/setup', [PickupController::class, 'setup'])->middleware('feature:pickups,view');
                // Busy days ahead and the riders for them. Served from stored counts.
                Route::get('/parcel-forecast', [ParcelForecastController::class, 'index'])->middleware('feature:busy_days,view');
                Route::get('/parcel-forecast/daily', [ParcelForecastController::class, 'daily'])->middleware('feature:busy_days,view');
                Route::get('/parcel-forecast/hours', [ParcelForecastController::class, 'hours'])->middleware('feature:busy_days,view');
                Route::get('/new-vendors', [NewVendorController::class, 'index'])->middleware('feature:new_vendors,view');
                Route::get('/label-entry', [LabelEntryController::class, 'index'])->middleware('feature:whatsapp_labels,view');
                Route::get('/dms-sync/rider-assignments', [DmsRiderController::class, 'assignments'])->middleware('feature:rider_cod_check,view');
                // Nepal Can Move vendor API — read-only pull + COD reconciliation.
                Route::get('/ncm/config', [NcmController::class, 'config'])->middleware('feature:ncm,view');
                Route::get('/dms-sync/tracking-link', [ParcelTrackingController::class, 'show'])->middleware('feature:dms_sync,view');
                Route::get('/ncm/balance-link', [NcmBalanceLinkController::class, 'show'])->middleware('feature:ncm,view');
                Route::get('/ncm/logs', [NcmController::class, 'logs'])->middleware('feature:ncm,view');
                Route::get('/ncm/orders', [NcmController::class, 'orders'])->middleware('feature:ncm,view');
                Route::get('/ncm/summary', [NcmController::class, 'summary'])->middleware('feature:ncm,view');
                Route::get('/ncm/reconciliation', [NcmController::class, 'reconciliation'])->middleware('feature:ncm,view');
                // NCM's own settlements, and the statement behind each one.
                // `export` before `{id}` so it is not read as a transfer id.
                Route::get('/ncm/cod-transfers', [NcmCodTransferController::class, 'index'])->middleware('feature:ncm,view');
                Route::get('/ncm/cod-transfers/export', [NcmCodTransferController::class, 'export'])->middleware('feature:ncm,view');
                // The books' own figures sit beside NCM's here, so it takes the
                // right to see expenses as well.
                Route::get('/ncm/cod-transfers/books', [NcmCodTransferController::class, 'books'])
                    ->middleware(['feature:ncm,view', 'feature:expenses,view']);
                Route::get('/ncm/cod-transfers/{id}', [NcmCodTransferController::class, 'show'])->middleware('feature:ncm,view');
                // Connections to outside systems. Read side here; writes and
                // manual pulls sit in the api-write group below.
                // What the vendor shops told us. Read-only by construction:
                // these are somebody else's records, and editing our copy would
                // only disagree with them until the next pull overwrote it.
                Route::get('/vendor-shop-data/summary', [VendorShopDataController::class, 'summary'])->middleware('feature:integrations,view');
                Route::get('/vendor-shop-data/{dataset}', [VendorShopDataController::class, 'index'])->middleware('feature:integrations,view');
                Route::get('/integrations', [IntegrationController::class, 'index'])->middleware('feature:integrations,view');
                Route::get('/integrations/modules', [IntegrationController::class, 'modules'])->middleware('feature:integrations,view');
                Route::get('/integrations/{id}/events', [IntegrationController::class, 'events'])->middleware('feature:integrations,view');
                Route::get('/intercompany', [IntercompanyController::class, 'index'])->middleware('feature:intercompany,view');
                Route::post('/intercompany', [IntercompanyController::class, 'store'])->middleware(['throttle:api-write', 'feature:intercompany,add']);
                Route::put('/intercompany/{id}', [IntercompanyController::class, 'update'])->middleware(['throttle:api-write', 'feature:intercompany,edit']);
                Route::delete('/intercompany/{id}', [IntercompanyController::class, 'destroy'])->middleware(['throttle:api-write', 'feature:intercompany,delete']);
                Route::get('/transactions/{transactionId}/comments', [CommentController::class, 'index']);
                // /entry-logs is shared infrastructure — the per-entry history
                // dialog on every transaction reads it — so it is deliberately
                // NOT gated by module:audit_log. Only /facets is exclusive to
                // the Audit Log page. Turning the module off removes the page
                // from the sidebar (via /my-features); it doesn't blind the
                // per-entry history everywhere else.
                Route::get('/entry-logs', [EntryLogController::class, 'index']);
                Route::get('/entry-logs/facets', [EntryLogController::class, 'facets'])->middleware('module:audit_log');
                // Deleted Entries — admin-only audit view + best-effort restore.
                Route::middleware('module:deleted_entries')->group(function () {
                    Route::get('/deleted-entries', [DeletedEntriesController::class, 'index']);
                    Route::get('/deleted-entries/modules', [DeletedEntriesController::class, 'modules']);
                    Route::patch('/deleted-entries/{logId}/reason', [DeletedEntriesController::class, 'updateReason']);
                    Route::post('/deleted-entries/{logId}/restore', [DeletedEntriesController::class, 'restore']);
                });
            });
            // Payment methods (admin CRUD) — listing open to anyone with company access
            Route::get('/payment-methods', [PaymentMethodController::class, 'index'])->middleware('throttle:api-read');
            Route::get('/payment-methods/balances', [PaymentMethodController::class, 'balances'])->middleware('throttle:api-read');
            Route::post('/payment-methods', [PaymentMethodController::class, 'store'])->middleware('throttle:api-write');
            Route::put('/payment-methods/{id}', [PaymentMethodController::class, 'update'])->middleware('throttle:api-write');
            Route::delete('/payment-methods/{id}', [PaymentMethodController::class, 'destroy'])->middleware('throttle:api-write');

            Route::middleware('throttle:api-write')->group(function () {
                Route::post('/transactions', [TransactionController::class, 'store']);
                Route::put('/online-orders/settings', [OnlineOrderController::class, 'updateSettings'])->middleware('feature:online_orders,edit');
                Route::post('/online-orders/script', [OnlineOrderController::class, 'script'])->middleware('feature:online_orders,edit');
                Route::post('/online-orders/accept-short', [OnlineOrderController::class, 'acceptShort'])->middleware('feature:online_orders,edit');
                Route::post('/online-orders/payments/{id}/right', [OnlineOrderController::class, 'right'])->middleware('feature:online_orders,edit');
                Route::put('/online-orders/payments/{id}/refund', [OnlineOrderController::class, 'refund'])->middleware('feature:online_orders,edit');
                Route::put('/online-orders/payments/{id}/paid-back', [OnlineOrderController::class, 'paidBack'])->middleware('feature:online_orders,edit');
                Route::put('/online-orders/invoices/{number}', [OnlineOrderController::class, 'invoicePaid'])->where('number', '[0-9]{3,20}')->middleware('feature:online_orders,edit');
                Route::put('/transactions/{id}', [TransactionController::class, 'update']);
                Route::delete('/transactions/{id}', [TransactionController::class, 'destroy']);
                Route::post('/transactions/batch-delete', [TransactionController::class, 'batchDelete']);
                // One request instead of one PUT per entry: a bulk approve of a
                // few hundred rows used to blow through the write rate limit.
                Route::post('/transactions/batch-approve', [TransactionController::class, 'batchApprove']);
                Route::post('/exchange-orders/{id}/verify', [ExchangeOrderController::class, 'verify'])
                    ->middleware('feature:exchange_orders,approve');
                Route::post('/exchange-orders/{id}/reject', [ExchangeOrderController::class, 'reject'])
                    ->middleware('feature:exchange_orders,approve');
                Route::post('/transactions/{id}/approve', [TransactionController::class, 'approve']);
                Route::post('/transactions/{id}/reject', [TransactionController::class, 'reject']);
                Route::post('/categories', [CategoryController::class, 'store']);
                Route::put('/categories/{id}', [CategoryController::class, 'update']);
                Route::delete('/categories/{id}', [CategoryController::class, 'destroy']);
                Route::put('/dms-sync/config', [DmsSyncController::class, 'updateConfig'])->middleware('feature:dms_sync,edit');
                Route::post('/dms-sync/run', [DmsSyncController::class, 'runSync'])->middleware('feature:dms_sync,edit');
                Route::post('/dms-sync/riders/run', [DmsRiderController::class, 'run'])->middleware('feature:rider_cod_check,edit');
                Route::post('/dms-sync/riders/run-month', [DmsRiderController::class, 'runMonth'])->middleware('feature:rider_cod_check,edit');
                Route::put('/parcel-forecast', [ParcelForecastController::class, 'update'])->middleware('feature:busy_days,edit');
                Route::put('/parcel-sorting/settings', [ParcelSortingController::class, 'updateSettings'])->middleware('feature:parcel_sorting,edit');
                Route::put('/parcel-sorting/learn', [ParcelSortingController::class, 'learn'])->middleware('feature:parcel_sorting,edit');
                Route::post('/parcel-sorting/run', [ParcelSortingController::class, 'run'])->middleware('feature:parcel_sorting,edit');
                Route::put('/parcel-sorting/parcels/{id}', [ParcelSortingController::class, 'choose'])->middleware('feature:parcel_sorting,edit');
                Route::post('/parcel-sorting/parcels/{id}/call', [ParcelSortingController::class, 'call'])->middleware('feature:parcel_sorting,edit');
                Route::put('/pickups/settings', [PickupController::class, 'updateSettings'])->middleware('feature:pickups,edit');
                Route::put('/pickups/vendors/{vendorId}', [PickupController::class, 'updateVendor'])->middleware('feature:pickups,edit');
                Route::put('/pickups/areas/{areaId}', [PickupController::class, 'updateArea'])->middleware('feature:pickups,edit');
                Route::post('/pickups/paste', [PickupController::class, 'paste'])->middleware('feature:pickups,edit');
                Route::put('/pickups/answers/{vendorId}', [PickupController::class, 'answer'])->middleware('feature:pickups,edit');
                Route::put('/pickups/{id}', [PickupController::class, 'update'])->middleware('feature:pickups,edit');
                Route::put('/dms-sync/collection-match', [DmsRiderController::class, 'collectionMatch'])->middleware('feature:rider_cod_check,edit');
                Route::put('/new-vendors/settings', [NewVendorController::class, 'updateSettings'])->middleware('feature:new_vendors,edit');
                Route::put('/label-entry/settings', [LabelEntryController::class, 'updateSettings'])->middleware('feature:whatsapp_labels,edit');
                Route::post('/label-entry/run', [LabelEntryController::class, 'run'])->middleware('feature:whatsapp_labels,edit');
                Route::put('/label-entry/clients/{id}', [LabelEntryController::class, 'updateClient'])->middleware('feature:whatsapp_labels,edit');
                Route::put('/label-entry/parcels/{id}', [LabelEntryController::class, 'handled'])->middleware('feature:whatsapp_labels,edit');
                Route::post('/dms-sync/rider-links', [DmsRiderController::class, 'link'])->middleware('feature:rider_cod_check,edit');
                Route::post('/dms-sync/test-connection', [DmsVendorController::class, 'testConnection'])->middleware('feature:dms_sync,edit');
                Route::post('/dms-sync/cod-report/refresh', [DmsCodReportController::class, 'refresh'])->middleware('feature:dms_cod_report,edit');
                // Reads the panel's header row and stores nothing: how the
                // column mapping gets checked against the real page.
                Route::post('/dms-sync/cod-report/probe', [DmsCodReportController::class, 'probe'])->middleware('feature:dms_cod_report,edit');
                Route::post('/dms-sync/vendors/discover', [DmsVendorController::class, 'discoverVendors'])->middleware('feature:dms_sync,edit');
                Route::post('/dms-sync/followed-shops', [DmsVendorController::class, 'followShop'])->middleware('feature:dms_sync,edit');
                Route::put('/dms-sync/vendors/{vendorAccountId}', [DmsVendorController::class, 'updateVendor'])->middleware('feature:dms_sync,edit');
                Route::post('/dms-sync/tracking-link', [ParcelTrackingController::class, 'issue'])->middleware('feature:dms_sync,edit');
                Route::put('/dms-sync/tracking-link', [ParcelTrackingController::class, 'update'])->middleware('feature:dms_sync,edit');
                Route::post('/ncm/balance-link', [NcmBalanceLinkController::class, 'issue'])->middleware('feature:ncm,edit');
                Route::put('/ncm/balance-link', [NcmBalanceLinkController::class, 'update'])->middleware('feature:ncm,edit');
                Route::put('/ncm/config', [NcmController::class, 'updateConfig'])->middleware('feature:ncm,edit');
                Route::post('/ncm/test-connection', [NcmController::class, 'testConnection'])->middleware('feature:ncm,edit');
                Route::post('/ncm/sync', [NcmController::class, 'runSync'])->middleware('feature:ncm,edit');
                Route::post('/ncm/cod-transfers/pull', [NcmCodTransferController::class, 'pull'])->middleware('feature:ncm,edit');
                // These write daily cash and expenses, so they take the right to
                // add both and not only the right to work the NCM page.
                Route::middleware(['feature:ncm,edit', 'feature:daily_cash,add', 'feature:expenses,add'])->group(function () {
                    Route::post('/ncm/cod-transfers/enter', [NcmCodTransferController::class, 'enter']);
                    Route::put('/ncm/cod-transfers/automatic', [NcmCodTransferController::class, 'automatic']);
                });
                Route::post('/ncm/cod-transfers/{id}/keep-typed', [NcmCodTransferController::class, 'keepTyped'])
                    ->middleware(['feature:ncm,edit', 'feature:daily_cash,delete', 'feature:expenses,delete']);
                Route::post('/integrations', [IntegrationController::class, 'store'])->middleware('feature:integrations,add');
                Route::put('/integrations/{id}', [IntegrationController::class, 'update'])->middleware('feature:integrations,edit');
                Route::post('/integrations/{id}/rotate', [IntegrationController::class, 'rotate'])->middleware('feature:integrations,edit');
                Route::post('/integrations/{id}/setup-link', [IntegrationController::class, 'setupLink'])->middleware('feature:integrations,edit');
                Route::post('/integrations/{id}/pull', [IntegrationController::class, 'pull'])->middleware('feature:integrations,edit');
                Route::delete('/integrations/{id}', [IntegrationController::class, 'destroy'])->middleware('feature:integrations,delete');
                Route::post('/transactions/{transactionId}/comments', [CommentController::class, 'store']);
                Route::post('/transactions/comment-counts', [CommentController::class, 'commentCounts']);
            });

            // === payroll module ===
            Route::middleware('module:payroll')->group(function () {
                Route::middleware('throttle:api-read')->group(function () {
                    Route::get('/staff/import/template', [StaffController::class, 'importTemplate'])->middleware('feature:staff,view');
                    Route::get('/staff', [StaffController::class, 'index'])->middleware('feature:staff,view');
                    Route::get('/delivery-areas', [DeliveryAreaController::class, 'index'])->middleware('feature:staff|delivery_areas,view');
                    Route::get('/delivery-areas/year', [DeliveryAreaController::class, 'year'])->middleware('feature:delivery_areas,view');
                    // The riders by name and area, so the page needs no Staff grant.
                    Route::get('/delivery-areas/riders', [DeliveryAreaController::class, 'riders'])->middleware('feature:delivery_areas,view');
                    Route::get('/delivery-areas/suggestions', [DeliveryAreaController::class, 'suggestions'])->middleware('feature:staff,edit');
                    Route::get('/documents/templates', [DocumentController::class, 'templates'])->middleware('feature:documents,view');
                    Route::get('/documents/prefill/{staffId}', [DocumentController::class, 'prefill'])->middleware('feature:documents,view');
                    Route::get('/documents/{id}', [DocumentController::class, 'show'])->middleware('feature:documents,view');
                    Route::get('/documents', [DocumentController::class, 'index'])->middleware('feature:documents,view');
                    Route::get('/salary-payments', [SalaryPaymentController::class, 'index'])->middleware('feature:salary,view');
                    Route::get('/payroll-summary', [SalaryPaymentController::class, 'payrollSummary'])->middleware('feature:salary,view');
                    Route::get('/advance-payments', [AdvancePaymentController::class, 'index'])->middleware('feature:advances,view');
                    Route::get('/daily-cash', [DailyCashController::class, 'index'])->middleware('feature:daily_cash,view');
                });
                Route::middleware('throttle:api-write')->group(function () {
                    Route::post('/staff/import', [StaffController::class, 'import'])->middleware('feature:staff,add');
                    Route::post('/staff', [StaffController::class, 'store'])->middleware('feature:staff,add');
                    Route::post('/delivery-areas', [DeliveryAreaController::class, 'store'])->middleware('feature:staff|delivery_areas,edit');
                    Route::post('/delivery-areas/starter', [DeliveryAreaController::class, 'starter'])->middleware('feature:delivery_areas,edit');
                    Route::put('/delivery-areas/year', [DeliveryAreaController::class, 'countYear'])->middleware('feature:delivery_areas,edit');
                    Route::put('/delivery-areas/riders/{staffId}', [DeliveryAreaController::class, 'setRider'])->middleware('feature:delivery_areas,edit');
                    Route::put('/delivery-areas/{id}', [DeliveryAreaController::class, 'update'])->middleware('feature:delivery_areas,edit');
                    Route::delete('/delivery-areas/{id}', [DeliveryAreaController::class, 'destroy'])->middleware('feature:delivery_areas,edit');
                    Route::put('/staff/{id}', [StaffController::class, 'update'])->middleware('feature:staff,edit');
                    Route::delete('/staff/{id}', [StaffController::class, 'destroy'])->middleware('feature:staff,delete');
                    // preview before the generic writes: it stores nothing and
                    // is the same render path as the save, so what is seen is
                    // what gets signed.
                    Route::post('/documents/preview', [DocumentController::class, 'preview'])->middleware('feature:documents,view');
                    Route::post('/documents', [DocumentController::class, 'store'])->middleware('feature:documents,add');
                    Route::delete('/documents/{id}', [DocumentController::class, 'destroy'])->middleware('feature:documents,delete');
                    Route::post('/salary-payments', [SalaryPaymentController::class, 'store'])->middleware('feature:salary,add');
                    Route::put('/salary-payments/{id}', [SalaryPaymentController::class, 'update'])->middleware('feature:salary,edit');
                    Route::post('/advance-payments', [AdvancePaymentController::class, 'store'])->middleware('feature:advances,add');
                    Route::put('/advance-payments/{id}', [AdvancePaymentController::class, 'update'])->middleware('feature:advances,edit');
                    Route::delete('/advance-payments/{id}', [AdvancePaymentController::class, 'destroy'])->middleware('feature:advances,delete');
                    Route::post('/advance-payments/{id}/recover', [AdvancePaymentController::class, 'recover'])->middleware('feature:advances,edit');
                    Route::post('/daily-cash', [DailyCashController::class, 'store'])->middleware('feature:daily_cash,add');
                    Route::put('/daily-cash/{id}', [DailyCashController::class, 'update'])->middleware('feature:daily_cash,edit');
                    Route::delete('/daily-cash/{id}', [DailyCashController::class, 'destroy'])->middleware('feature:daily_cash,delete');
                    Route::post('/daily-cash/{id}/approve', [DailyCashController::class, 'approve'])->middleware('feature:daily_cash,approve');
                    Route::post('/daily-cash/{id}/reject', [DailyCashController::class, 'reject'])->middleware('feature:daily_cash,approve');
                    // Before the {id} routes, so a batch is never read as an id.
                    Route::post('/salary-payments/batch-approve', [SalaryPaymentController::class, 'batchApprove'])->middleware('feature:salary,approve');
                    Route::post('/salary-payments/{id}/approve', [SalaryPaymentController::class, 'approve'])->middleware('feature:salary,approve');
                    Route::post('/salary-payments/{id}/reject', [SalaryPaymentController::class, 'reject'])->middleware('feature:salary,approve');
                    Route::post('/advance-payments/{id}/approve', [AdvancePaymentController::class, 'approve'])->middleware('feature:advances,approve');
                    Route::post('/advance-payments/{id}/reject', [AdvancePaymentController::class, 'reject'])->middleware('feature:advances,approve');
                    Route::post('/payroll-runs', [PayrollRunController::class, 'store'])->middleware('feature:salary,add');
                });

                // === Rider daily collections (admin side) ===
                Route::middleware('throttle:api-read')->group(function () {
                    Route::get('/daily-collections', [DailyCollectionController::class, 'index'])->middleware('feature:daily_cash,view');
                });
                Route::middleware('throttle:api-write')->group(function () {
                    Route::put('/daily-collections/{id}', [DailyCollectionController::class, 'update'])->middleware('feature:daily_cash,edit');
                    Route::post('/daily-collections/{id}/approve', [DailyCollectionController::class, 'approve'])->middleware('feature:daily_cash,approve');
                    Route::post('/daily-collections/{id}/reject', [DailyCollectionController::class, 'reject'])->middleware('feature:daily_cash,approve');
                });

                // === Daily cash penalty (settings + computed penalties) ===
                Route::middleware('throttle:api-read')->group(function () {
                    Route::get('/daily-cash-penalties/settings', [DailyCashPenaltyController::class, 'getSettings'])->middleware('feature:daily_cash,view');
                    Route::get('/daily-cash-penalties', [DailyCashPenaltyController::class, 'index'])->middleware('feature:daily_cash,view');
                });
                Route::middleware('throttle:api-write')->group(function () {
                    Route::put('/daily-cash-penalties/settings', [DailyCashPenaltyController::class, 'updateSettings'])->middleware('feature:daily_cash,edit');
                    Route::post('/daily-cash-penalties/recompute', [DailyCashPenaltyController::class, 'recompute'])->middleware('feature:daily_cash,approve');
                    Route::post('/daily-cash-penalties/{id}/waive', [DailyCashPenaltyController::class, 'waive'])->middleware('feature:daily_cash,approve');
                });

                // === Leave requests (admin side) ===
                Route::middleware('throttle:api-read')->group(function () {
                    Route::get('/leave-requests', [LeaveRequestController::class, 'index'])->middleware('feature:attendance,view');
                    Route::get('/leave-requests/{id}/cover', [LeaveRequestController::class, 'cover'])->middleware('feature:attendance,view');
                });
                Route::middleware('throttle:api-write')->group(function () {
                    Route::post('/leave-requests', [LeaveRequestController::class, 'adminStore'])->middleware('feature:attendance,add');
                    Route::post('/leave-requests/{id}/approve', [LeaveRequestController::class, 'approve'])->middleware('feature:attendance,approve');
                    Route::post('/leave-requests/{id}/reject', [LeaveRequestController::class, 'reject'])->middleware('feature:attendance,approve');
                });

                // === Attendance + HR reports (admin side) ===
                Route::middleware('throttle:api-read')->group(function () {
                    Route::get('/attendance', [AttendanceController::class, 'index'])->middleware('feature:attendance,view');
                    Route::get('/attendance/summary', [AttendanceController::class, 'summary'])->middleware('feature:attendance,view');
                    // Realtime rider/staff location map feed.
                    Route::get('/live-locations', [LiveLocationController::class, 'index'])->middleware('feature:live_locations,view');
                    Route::get('/live-locations/{staffId}/trail', [LiveLocationController::class, 'trail'])->middleware('feature:live_locations,view');
                    Route::get('/hr/overview', [HrReportController::class, 'overview'])->middleware('feature:hr,view');
                    Route::get('/hr/rider-performance', [HrReportController::class, 'riderPerformance'])->middleware('feature:hr,view');
                    // Counts and totals only. Pay is left out without the salary grant.
                    Route::get('/hr/analytics', [HrAnalyticsController::class, 'show'])->middleware('feature:hr_analytics,view');
                    Route::get('/hr/onboarding', [HrOnboardingController::class, 'show'])->middleware('feature:hr_onboarding,view');
                    Route::get('/hr/onboarding/links', [HrOnboardingController::class, 'links'])->middleware('feature:hr_onboarding,view');
                    Route::get('/hr/onboarding/jobs', [HrOnboardingController::class, 'jobs'])->middleware('feature:hr_onboarding,view');
                    Route::get('/hr/onboarding/forms', [HrOnboardingController::class, 'forms'])->middleware('feature:hr_onboarding,view');
                    Route::get('/hr/leave-summary', [HrReportController::class, 'leaveSummary'])->middleware('feature:attendance,view');
                    Route::get('/hr/payroll-vs-attendance', [HrReportController::class, 'payrollVsAttendance'])->middleware('feature:attendance,view');
                    Route::get('/salary-payments/attendance-payable', [SalaryPaymentController::class, 'attendancePayable'])->middleware('feature:salary,view');
                });
                Route::middleware('throttle:api-write')->group(function () {
                    Route::post('/attendance/bulk', [AttendanceController::class, 'bulkUpsert'])->middleware('feature:attendance,add');
                    Route::put('/attendance/{id}', [AttendanceController::class, 'update'])->middleware('feature:attendance,edit');
                    Route::delete('/attendance/{id}', [AttendanceController::class, 'destroy'])->middleware('feature:attendance,delete');
                    Route::post('/attendance/{id}/overtime', [AttendanceController::class, 'reviewOvertime'])->middleware('feature:attendance,approve');
                });

                // === Onboarding: the link to the onboarding system, and the joining
                // forms it hands over. Opening a form, or deciding one, asks for the
                // person's own PIN on the server: these hold ID, bank and family details.
                Route::middleware('throttle:api-write')->group(function () {
                    Route::post('/hr/onboarding/connect', [HrOnboardingController::class, 'connect'])->middleware('feature:hr_onboarding,add');
                    Route::post('/hr/onboarding/set-up', [HrOnboardingController::class, 'setUp'])->middleware('feature:hr_onboarding,add');
                    Route::post('/hr/onboarding/disconnect', [HrOnboardingController::class, 'disconnect'])->middleware('feature:hr_onboarding,add');
                    Route::post('/hr/onboarding/jobs', [HrOnboardingController::class, 'storeJob'])->middleware('feature:hr_onboarding,add');
                    Route::post('/hr/onboarding/jobs/{job}/ad', [HrOnboardingController::class, 'reportAd'])->middleware('feature:hr_onboarding,add');
                    Route::post('/hr/onboarding/hiring-links', [HrOnboardingController::class, 'storeHiringLink'])->middleware('feature:hr_onboarding,add');
                    Route::post('/hr/onboarding/joining-links', [HrOnboardingController::class, 'storeJoiningLink'])->middleware('feature:hr_onboarding,add');
                    Route::post('/hr/onboarding/forms/{id}/open', [HrOnboardingController::class, 'open'])->middleware('feature:hr_onboarding,add');
                    Route::post('/hr/onboarding/forms/{id}/files/{kind}', [HrOnboardingController::class, 'file'])->middleware('feature:hr_onboarding,add');
                    Route::post('/hr/onboarding/forms/{id}/approve', [HrOnboardingController::class, 'approve'])->middleware('feature:hr_onboarding,add');
                    Route::post('/hr/onboarding/forms/{id}/reject', [HrOnboardingController::class, 'reject'])->middleware('feature:hr_onboarding,add');
                });

                // === Fingerprint punches (devices, user links, punch footage) ===
                Route::middleware('throttle:api-read')->group(function () {
                    Route::get('/biometric/devices', [BiometricController::class, 'devices'])->middleware('feature:fingerprint_punches,view');
                    Route::get('/biometric/users', [BiometricController::class, 'users'])->middleware('feature:fingerprint_punches,view');
                    Route::get('/biometric/punches', [BiometricController::class, 'punches'])->middleware('feature:fingerprint_punches,view');
                    Route::get('/biometric/punches/{id}/photo', [BiometricController::class, 'photo'])->middleware('feature:fingerprint_punches,view');
                    Route::get('/biometric/punches/{id}/clip', [BiometricController::class, 'clip'])->middleware('feature:fingerprint_punches,view');
                });
                Route::middleware('throttle:api-write')->group(function () {
                    Route::post('/biometric/devices', [BiometricController::class, 'storeDevice'])->middleware('feature:fingerprint_punches,approve');
                    Route::delete('/biometric/devices/{id}', [BiometricController::class, 'revokeDevice'])->middleware('feature:fingerprint_punches,approve');
                    Route::put('/biometric/users/{id}', [BiometricController::class, 'linkUser'])->middleware('feature:fingerprint_punches,approve');
                });

                // === Complaints (staff/rider lodge → admin only sees) ===
                Route::middleware('module:complaints')->group(function () {
                    Route::middleware('throttle:api-read')->group(function () {
                        Route::get('/complaints', [ComplaintController::class, 'index']);
                    });
                    Route::middleware('throttle:api-write')->group(function () {
                        Route::post('/complaints/{id}/review', [ComplaintController::class, 'review']);
                        Route::delete('/complaints/{id}', [ComplaintController::class, 'destroy']);
                    });
                });

                // === Attendance change requests (lock-override workflow) ===
                Route::middleware('throttle:api-read')->group(function () {
                    Route::get('/attendance/change-requests', [AttendanceChangeRequestController::class, 'index'])->middleware('feature:attendance,view');
                });
                Route::middleware('throttle:api-write')->group(function () {
                    Route::post('/attendance/change-requests', [AttendanceChangeRequestController::class, 'store'])->middleware('feature:attendance,view');
                    Route::post('/attendance/change-requests/{id}/approve', [AttendanceChangeRequestController::class, 'approve'])->middleware('feature:attendance,approve');
                    Route::post('/attendance/change-requests/{id}/reject', [AttendanceChangeRequestController::class, 'reject'])->middleware('feature:attendance,approve');
                });
            });

            // === banking module ===
            Route::middleware('module:banking')->group(function () {
                Route::middleware('throttle:api-read')->group(function () {
                    Route::get('/bank-accounts', [BankAccountController::class, 'index'])->middleware('feature:bank_recon,view');
                    Route::get('/bank-accounts/{id}', [BankAccountController::class, 'show'])->middleware('feature:bank_recon,view');
                    Route::get('/bank-reconciliation', [BankReconciliationController::class, 'index'])->middleware('feature:bank_recon,view');
                    // What did not agree between the DMS, riders' entries, Fonepay and the bank. Its own list only.
                    Route::get('/money-check', [MoneyCheckController::class, 'index'])->middleware('feature:money_check,view');
                    Route::get('/bank-reconciliation/review', [BankMatchController::class, 'review'])->middleware('feature:bank_recon,view');
                    Route::get('/bank-reconciliation/sort-preview', [BankSortController::class, 'preview'])->middleware('feature:bank_recon,view');
                    Route::get('/cod-cashouts', [CodCashoutController::class, 'index'])->middleware('feature:cod_cashout,view');
                    // What each vendor gets back for a month. Stored rows only.
                    Route::get('/vendor-rebates', [VendorRebateController::class, 'index'])->middleware('feature:vendor_rebates,view');
                    // Customers' names and phones are in it, so looking at the page is not enough.
                    Route::get('/vendor-rebates/download', [VendorRebateController::class, 'download'])->middleware('feature:vendor_rebates,edit');
                    Route::get('/cod-flow', [CodCashoutController::class, 'flow'])->middleware('feature:cod_cashout,view');
                    // Who is due to be paid on a given day — weekly vendor
                    // arrangements and dated scheduled payments in one list.
                    Route::get('/cod-cashouts/payment-calendar', [CodCashoutController::class, 'paymentCalendar'])->middleware('feature:cod_cashout,view');
                    // Why each settlement did or didn't reach its vendor's books.
                    Route::get('/cod-cashouts/mirror-status', [CodCashoutController::class, 'mirrorStatus'])->middleware('feature:cod_cashout,view');
                    // What of these settlements has reached this company's own
                    // books — the answer to "the charges say one thing and my
                    // expenses say another".
                    Route::get('/cod-cashouts/ledger-reconciliation', [CodCashoutController::class, 'ledgerReconciliation'])->middleware('feature:cod_cashout,view');
                    // Cashouts filled from the DMS's invoices, and the invoice itself.
                    Route::get('/cashout-invoices', [CashoutInvoiceController::class, 'index'])->middleware('feature:cod_cashout,view');
                    Route::get('/vendor-bills', [VendorBillController::class, 'index'])->middleware('feature:cod_cashout,view');
                    // Vendors' parcels waiting for an invoice in the DMS, and COD kept back.
                    Route::get('/ready-to-invoice', [ReadyToInvoiceController::class, 'index'])->middleware('feature:cod_cashout,view');
                    Route::get('/ready-to-invoice/parcels', [ReadyToInvoiceController::class, 'parcels'])->middleware('feature:cod_cashout,view');
                    Route::get('/ready-to-invoice/dates', [ReadyToInvoiceController::class, 'dates'])->middleware('feature:cod_cashout,view');
                    Route::get('/vendor-holds', [VendorHoldController::class, 'index'])->middleware('feature:cod_cashout,view');
                    Route::get('/cashout-invoices/lookup', [CashoutInvoiceController::class, 'lookup'])->middleware('feature:cod_cashout,view');
                    Route::get('/cashout-invoices/{number}/pdf', [CashoutInvoiceController::class, 'pdf'])->where('number', '[0-9]{3,8}')->middleware('feature:cod_cashout,view');
                    Route::get('/payment-balances', [PaymentBalanceController::class, 'index'])->middleware('feature:bank_recon,view');
                });
                Route::middleware('throttle:api-write')->group(function () {
                    Route::post('/bank-accounts', [BankAccountController::class, 'store'])->middleware('feature:bank_recon,add');
                    Route::put('/bank-accounts/{id}', [BankAccountController::class, 'update'])->middleware('feature:bank_recon,edit');
                    Route::delete('/bank-accounts/{id}', [BankAccountController::class, 'destroy'])->middleware('feature:bank_recon,delete');
                    Route::post('/bank-reconciliation/import', [BankReconciliationController::class, 'import'])->middleware('feature:bank_recon,add');
                    Route::post('/bank-reconciliation/lines', [BankSortController::class, 'addLines'])->middleware('feature:bank_recon,add');
                    Route::delete('/bank-reconciliation/imports/{batchId}', [BankSortController::class, 'removeImport'])->middleware('feature:bank_recon,delete');
                    Route::post('/bank-reconciliation/sort', [BankSortController::class, 'sort'])->middleware('feature:bank_recon,edit');
                    Route::delete('/bank-reconciliation/sorts/{sortId}', [BankSortController::class, 'undoSort'])->middleware('feature:bank_recon,edit');
                    Route::put('/money-check/feeds/slack', [MoneyFeedController::class, 'slack'])->middleware('feature:money_check,edit');
                    Route::post('/money-check/feeds/{kind}/script', [MoneyFeedController::class, 'script'])->middleware('feature:money_check,edit');
                    Route::delete('/money-check/feeds/{kind}', [MoneyFeedController::class, 'stop'])->middleware('feature:money_check,edit');
                    Route::put('/money-check/settings', [MoneyCheckController::class, 'updateSettings'])->middleware('feature:money_check,edit');
                    Route::post('/money-check/run', [MoneyCheckController::class, 'run'])->middleware('feature:money_check,edit');
                    Route::put('/money-check/gaps/{id}', [MoneyCheckController::class, 'explain'])->middleware('feature:money_check,edit');
                    Route::post('/bank-reconciliation/confirm', [BankMatchController::class, 'confirm'])->middleware('feature:bank_recon,edit');
                    Route::delete('/bank-reconciliation/confirmed/{matchId}', [BankMatchController::class, 'undo'])->middleware('feature:bank_recon,edit');
                    Route::post('/bank-reconciliation/{id}/convert', [BankReconciliationController::class, 'convert'])->middleware('feature:bank_recon,edit');
                    Route::post('/bank-reconciliation/remove-duplicates', [BankReconciliationController::class, 'removeDuplicates'])->middleware('feature:bank_recon,delete');
                    Route::post('/cod-cashouts', [CodCashoutController::class, 'store'])->middleware('feature:cod_cashout,add');
                    Route::put('/cod-cashouts/{id}', [CodCashoutController::class, 'update'])->middleware('feature:cod_cashout,edit');
                    Route::delete('/cod-cashouts/{id}', [CodCashoutController::class, 'destroy'])->middleware('feature:cod_cashout,delete');
                    Route::post('/cod-cashouts/{id}/approve', [CodCashoutController::class, 'approve'])->middleware('feature:cod_cashout,approve');
                    Route::post('/cod-cashouts/{id}/reject', [CodCashoutController::class, 'reject'])->middleware('feature:cod_cashout,approve');
                    Route::put('/vendor-rebates/settings', [VendorRebateController::class, 'updateSettings'])->middleware('feature:vendor_rebates,approve');
                    Route::put('/vendor-rebates/amounts', [VendorRebateController::class, 'amounts'])->middleware('feature:vendor_rebates,edit');
                    Route::put('/vendor-rebates/vendor', [VendorRebateController::class, 'vendor'])->middleware('feature:vendor_rebates,edit');
                    Route::put('/vendor-rebates/vendors', [VendorRebateController::class, 'vendors'])->middleware('feature:vendor_rebates,edit');
                    Route::post('/vendor-rebates/read', [VendorRebateController::class, 'read'])->middleware('feature:vendor_rebates,edit');
                    Route::post('/vendor-rebates/approve', [VendorRebateController::class, 'approve'])->middleware('feature:vendor_rebates,approve');
                    Route::put('/vendor-rebates/{id}/given', [VendorRebateController::class, 'given'])->middleware('feature:vendor_rebates,approve');
                    Route::delete('/vendor-rebates/{id}', [VendorRebateController::class, 'undo'])->middleware('feature:vendor_rebates,approve');
                    Route::put('/cashout-invoices/settings', [CashoutInvoiceController::class, 'updateSettings'])->middleware('feature:cod_cashout,approve');
                    Route::post('/cashout-invoices/read', [CashoutInvoiceController::class, 'read'])->middleware('feature:cod_cashout,edit');
                    Route::post('/cashout-invoices/{id}/cashout', [CashoutInvoiceController::class, 'make'])->middleware('feature:cod_cashout,add');
                    Route::put('/vendor-bills/settings', [VendorBillController::class, 'updateSettings'])->middleware('feature:cod_cashout,approve');
                    Route::post('/vendor-bills', [VendorBillController::class, 'store'])->middleware('feature:cod_cashout,add');
                    Route::post('/vendor-bills/{id}/payment', [VendorBillController::class, 'pay'])->middleware('feature:cod_cashout,edit');
                    Route::post('/vendor-bills/{id}/cashout', [VendorBillController::class, 'takeOff'])->middleware('feature:cod_cashout,edit');
                    Route::post('/vendor-bills/{id}/cancel', [VendorBillController::class, 'cancel'])->middleware('feature:cod_cashout,delete');
                    // Makes a real invoice in the DMS, for one vendor and only when a person presses.
                    Route::post('/ready-to-invoice', [ReadyToInvoiceController::class, 'store'])->middleware('feature:cod_cashout,add');
                    Route::put('/ready-to-invoice/settings', [ReadyToInvoiceController::class, 'updateSettings'])->middleware('feature:cod_cashout,approve');
                    Route::post('/cod-cashouts/{id}/hold', [VendorHoldController::class, 'store'])->middleware('feature:cod_cashout,edit');
                    Route::post('/vendor-holds/{id}/release', [VendorHoldController::class, 'release'])->middleware('feature:cod_cashout,edit');
                    Route::post('/vendor-holds/{id}/cancel', [VendorHoldController::class, 'cancel'])->middleware('feature:cod_cashout,edit');
                    Route::post('/cod-cashouts/{id}/combine', [CashoutInvoiceController::class, 'combine'])->middleware('feature:cod_cashout,edit');
                    Route::post('/payment-balances', [PaymentBalanceController::class, 'store'])->middleware('feature:bank_recon,edit');
                });

                // GL-aware reconciliation (new)
                Route::middleware('throttle:api-write')->group(function () {
                    Route::post('/bank-statements/import', [GlBankReconciliationController::class, 'import'])->middleware('feature:bank_recon,add');
                    Route::post('/bank-matches', [GlBankReconciliationController::class, 'match'])->middleware('feature:bank_recon,edit');
                    Route::delete('/bank-matches/{bankTransactionId}', [GlBankReconciliationController::class, 'unmatch'])->middleware('feature:bank_recon,edit');
                    Route::post('/bank-reconciliations', [GlBankReconciliationController::class, 'start'])->middleware('feature:bank_recon,add');
                    Route::post('/bank-reconciliations/{reconId}/complete', [GlBankReconciliationController::class, 'complete'])->middleware('feature:bank_recon,approve');
                });
            });

            // === Contra entries & cash reconciliation (no module gate — always available) ===
            Route::middleware('throttle:api-read')->group(function () {
                Route::get('/contra-entries', [ContraEntryController::class, 'index'])->middleware('feature:contra,view');
                Route::get('/cash-reconciliations', [CashReconciliationController::class, 'index'])->middleware('feature:cash_reconciliation,view');
            });
            Route::middleware('throttle:api-write')->group(function () {
                Route::post('/contra-entries', [ContraEntryController::class, 'store'])->middleware('feature:contra,add');
                Route::put('/contra-entries/{id}', [ContraEntryController::class, 'update'])->middleware('feature:contra,edit');
                Route::delete('/contra-entries/{id}', [ContraEntryController::class, 'destroy'])->middleware('feature:contra,delete');
                Route::post('/cash-reconciliations', [CashReconciliationController::class, 'store'])->middleware('feature:cash_reconciliation,add');
                Route::put('/cash-reconciliations/{id}', [CashReconciliationController::class, 'update'])->middleware('feature:cash_reconciliation,edit');
                Route::delete('/cash-reconciliations/{id}', [CashReconciliationController::class, 'destroy'])->middleware('feature:cash_reconciliation,delete');
                Route::get('/scheduled-payments', [ScheduledPaymentController::class, 'index'])->middleware('feature:vendors,view');
                Route::post('/scheduled-payments', [ScheduledPaymentController::class, 'store'])->middleware('feature:vendors,add');
                Route::put('/scheduled-payments/{id}', [ScheduledPaymentController::class, 'update'])->middleware('feature:vendors,edit');
                Route::delete('/scheduled-payments/{id}', [ScheduledPaymentController::class, 'destroy'])->middleware('feature:vendors,delete');
                Route::post('/scheduled-payments/{id}/advance', [ScheduledPaymentController::class, 'advance'])->middleware('feature:vendors,edit');
            });

            // The staff picker. Deliberately outside `module:payroll` and gated on
            // no single feature: it serves names to whichever module the caller
            // already holds (see StaffController::options), and several of those
            // modules — expense vouchers among them — live outside payroll.
            Route::get('/staff/options', [StaffController::class, 'options'])
                ->middleware('throttle:api-read');

            // === Expense vouchers (rider requests → admin approval → expense) ===
            Route::middleware('throttle:api-read')->group(function () {
                Route::get('/expense-vouchers', [ExpenseVoucherController::class, 'index'])->middleware('feature:expense_vouchers,view');
                // Before the {id} route, or "people" and "rider-usual" are read as voucher ids.
                Route::get('/expense-vouchers/people', [ExpenseVoucherController::class, 'people'])->middleware('feature:expense_vouchers,view');
                Route::get('/expense-vouchers/rider-usual', [ExpenseVoucherController::class, 'riderUsual'])->middleware('feature:expense_vouchers,view');
                Route::get('/expense-vouchers/{id}', [ExpenseVoucherController::class, 'show'])->middleware('feature:expense_vouchers,view');
                // Counts for everybody who sees the voucher; the parcels only with Rider COD Check.
                Route::get('/expense-vouchers/{id}/deliveries', [ExpenseVoucherController::class, 'deliveries'])->middleware('feature:expense_vouchers,view');
                Route::get('/expense-vouchers/{id}/log', [ExpenseVoucherController::class, 'log'])->middleware('feature:expense_vouchers,view');
            });
            Route::middleware('throttle:api-write')->group(function () {
                Route::post('/expense-vouchers', [ExpenseVoucherController::class, 'store'])->middleware('feature:expense_vouchers,add');
                Route::put('/expense-vouchers/{id}', [ExpenseVoucherController::class, 'update'])->middleware('feature:expense_vouchers,edit');
                Route::delete('/expense-vouchers/{id}', [ExpenseVoucherController::class, 'destroy'])->middleware('feature:expense_vouchers,delete');
                // Verification is its own grant, so the person who checks the
                // claim need not be one who can release money for it.
                Route::post('/expense-vouchers/{id}/verify', [ExpenseVoucherController::class, 'verify'])->middleware('feature:expense_vouchers,verify');
                Route::post('/expense-vouchers/{id}/fail-verification', [ExpenseVoucherController::class, 'failVerification'])->middleware('feature:expense_vouchers,verify');
                Route::post('/expense-vouchers/batch-approve', [ExpenseVoucherController::class, 'batchApprove'])->middleware('feature:expense_vouchers,approve');
                Route::post('/expense-vouchers/{id}/approve', [ExpenseVoucherController::class, 'approve'])->middleware('feature:expense_vouchers,approve');
                Route::post('/expense-vouchers/{id}/reject', [ExpenseVoucherController::class, 'reject'])->middleware('feature:expense_vouchers,approve');
            });

            // === Creditors (vendor receivables — delivery charges to collect) ===
            Route::middleware('throttle:api-read')->group(function () {
                Route::get('/creditors', [CreditorController::class, 'index'])->middleware('feature:vendors,view');
                Route::get('/creditors/from-cashouts', [CreditorController::class, 'fromCashouts'])->middleware('feature:vendors,view');
                Route::get('/creditors/{id}', [CreditorController::class, 'show'])->middleware('feature:vendors,view');
            });
            Route::middleware('throttle:api-write')->group(function () {
                Route::post('/creditors', [CreditorController::class, 'store'])->middleware('feature:vendors,add');
                Route::put('/creditors/{id}', [CreditorController::class, 'update'])->middleware('feature:vendors,edit');
                Route::delete('/creditors/{id}', [CreditorController::class, 'destroy'])->middleware('feature:vendors,delete');
                Route::post('/creditors/{id}/collect', [CreditorController::class, 'collect'])->middleware('feature:vendors,edit');
                Route::post('/creditors/{id}/cancel', [CreditorController::class, 'cancel'])->middleware('feature:vendors,edit');
            });

            // === Loans borrowed & payables (liabilities the company owes) ===
            Route::middleware('throttle:api-read')->group(function () {
                Route::get('/liabilities', [LiabilityController::class, 'index'])->middleware('feature:payables,view');
            });
            Route::middleware('throttle:api-write')->group(function () {
                Route::post('/liabilities', [LiabilityController::class, 'store'])->middleware('feature:payables,add');
                Route::put('/liabilities/{id}', [LiabilityController::class, 'update'])->middleware('feature:payables,edit');
                Route::delete('/liabilities/{id}', [LiabilityController::class, 'destroy'])->middleware('feature:payables,delete');
                Route::post('/liabilities/{id}/repay', [LiabilityController::class, 'repay'])->middleware('feature:payables,edit');
            });

            // === ar module (Sales / Invoices) ===
            Route::middleware('module:ar')->group(function () {
                Route::middleware('throttle:api-read')->group(function () {
                    Route::get('/customers', [CustomerController::class, 'index']);
                    Route::get('/customers/{customerId}', [CustomerController::class, 'show']);
                    Route::get('/invoices', [InvoiceController::class, 'index']);
                    Route::get('/invoices/{invoiceId}', [InvoiceController::class, 'show']);
                    Route::get('/reports/ar-aging', [InvoiceController::class, 'aging']);
                    Route::get('/customer-payments', [CustomerPaymentController::class, 'index']);
                });
                Route::middleware('throttle:api-write')->group(function () {
                    Route::post('/customers', [CustomerController::class, 'store']);
                    Route::put('/customers/{customerId}', [CustomerController::class, 'update']);
                    Route::delete('/customers/{customerId}', [CustomerController::class, 'destroy']);
                    Route::post('/invoices', [InvoiceController::class, 'store']);
                    Route::post('/invoices/{invoiceId}/post', [InvoiceController::class, 'post']);
                    Route::post('/invoices/{invoiceId}/void', [InvoiceController::class, 'void']);
                    Route::post('/customer-payments', [CustomerPaymentController::class, 'store']);
                });
            });

            // === inventory module ===
            Route::middleware('module:inventory')->group(function () {
                Route::middleware('throttle:api-read')->group(function () {
                    Route::get('/items', [ItemController::class, 'index']);
                    Route::get('/items/{itemId}', [ItemController::class, 'show']);
                    Route::get('/warehouses', [WarehouseController::class, 'index']);
                    Route::get('/stock-movements', [StockController::class, 'movements']);
                    Route::get('/reports/stock-valuation', [StockController::class, 'valuation']);
                });
                Route::middleware('throttle:api-write')->group(function () {
                    Route::post('/items', [ItemController::class, 'store']);
                    Route::put('/items/{itemId}', [ItemController::class, 'update']);
                    Route::delete('/items/{itemId}', [ItemController::class, 'destroy']);
                    Route::post('/warehouses', [WarehouseController::class, 'store']);
                    Route::post('/stock-adjustments', [StockController::class, 'adjust']);
                });
            });

            // === fixed_assets module ===
            Route::middleware('module:fixed_assets')->group(function () {
                Route::middleware('throttle:api-read')->group(function () {
                    Route::get('/fixed-assets', [FixedAssetController::class, 'index'])->middleware('feature:fixed_assets,view');
                    Route::get('/fixed-assets/{assetId}', [FixedAssetController::class, 'show'])->middleware('feature:fixed_assets,view');
                    Route::get('/reports/asset-register', [FixedAssetController::class, 'register'])->middleware('feature:fixed_assets,view');
                    Route::get('/fixed-asset-categories', [FixedAssetCategoryController::class, 'index'])->middleware('feature:fixed_assets,view');
                });
                Route::middleware('throttle:api-write')->group(function () {
                    Route::post('/fixed-assets', [FixedAssetController::class, 'store'])->middleware('feature:fixed_assets,add');
                    Route::put('/fixed-assets/{assetId}', [FixedAssetController::class, 'update'])->middleware('feature:fixed_assets,edit');
                    Route::delete('/fixed-assets/{assetId}', [FixedAssetController::class, 'destroy'])->middleware('feature:fixed_assets,delete');
                    Route::post('/fixed-assets/{assetId}/run-depreciation', [FixedAssetController::class, 'runDepreciation'])->middleware('feature:fixed_assets,edit');
                    Route::post('/fixed-assets/{assetId}/dispose', [FixedAssetController::class, 'dispose'])->middleware('feature:fixed_assets,edit');
                    Route::post('/fixed-asset-categories', [FixedAssetCategoryController::class, 'store'])->middleware('feature:fixed_assets,add');
                    Route::put('/fixed-asset-categories/{categoryId}', [FixedAssetCategoryController::class, 'update'])->middleware('feature:fixed_assets,edit');
                    Route::delete('/fixed-asset-categories/{categoryId}', [FixedAssetCategoryController::class, 'destroy'])->middleware('feature:fixed_assets,delete');
                });
            });

            // Vendors directory — available to every company (used by COD Cashout,
            // scheduled payments, and the AP module). AP-specific endpoints below
            // are still gated by `module:ap`. Per-user `vendors` feature grants
            // are enforced via the `feature:` middleware.
            Route::middleware('throttle:api-read')->group(function () {
                Route::get('/vendors/import/template', [VendorController::class, 'importTemplate'])->middleware('feature:vendors,view');
                Route::get('/vendors', [VendorController::class, 'index'])->middleware('feature:vendors,view');
                Route::get('/vendors/{id}/statement', [VendorController::class, 'statement'])->middleware('feature:vendors,view');
                Route::get('/vendors/{id}', [VendorController::class, 'show'])->middleware('feature:vendors,view');
            });
            Route::middleware('throttle:api-write')->group(function () {
                Route::post('/vendors/import', [VendorController::class, 'import'])->middleware('feature:vendors,add');
                Route::post('/vendors', [VendorController::class, 'store'])->middleware('feature:vendors,add');
                // Give a vendor its own books: a company with its own chart of
                // accounts, modules and DMS connection.
                Route::post('/vendors/{vendorId}/portal', [VendorController::class, 'createPortal'])->middleware('feature:vendors,add');
                // Join a vendor to a company that already exists, instead of
                // provisioning a new one.
                Route::post('/vendors/{vendorId}/portal/attach', [VendorController::class, 'attachPortal'])->middleware('feature:vendors,edit');
                // The vendor's own login to that portal. Provisioning attaches
                // the courier admin who pressed the button, so without this the
                // vendor has a workspace it cannot reach.
                Route::post('/vendors/{vendorId}/portal/access', [VendorController::class, 'portalAccess'])->middleware('feature:vendors,edit');
                Route::delete('/vendors/{vendorId}/portal/access', [VendorController::class, 'revokePortalAccess'])->middleware('feature:vendors,edit');
                // The vendor's own DMS login, used under `vendor_key` auth.
                // Lives with the vendor because that is where an operator keeps
                // everything else about them — nothing else could write it.
                Route::put('/vendors/{vendorId}/dms-credentials', [VendorController::class, 'dmsCredentials'])->middleware('feature:vendors,edit');
                Route::delete('/vendors/duplicates', [VendorController::class, 'removeDuplicates'])->middleware('feature:vendors,delete');
                Route::put('/vendors/{id}', [VendorController::class, 'update'])->middleware('feature:vendors,edit');
                Route::delete('/vendors/{id}', [VendorController::class, 'destroy'])->middleware('feature:vendors,delete');
            });

            // === ap module (Purchases / Bills / Vendor Payments) ===
            Route::middleware('module:ap')->group(function () {
                Route::middleware('throttle:api-read')->group(function () {
                    Route::get('/bills', [BillController::class, 'index']);
                    Route::get('/bills/{billId}', [BillController::class, 'show']);
                    Route::get('/reports/ap-aging', [BillController::class, 'aging']);
                    Route::get('/vendor-payments', [VendorPaymentController::class, 'index']);
                });
                Route::middleware('throttle:api-write')->group(function () {
                    Route::post('/bills', [BillController::class, 'store']);
                    Route::post('/bills/{billId}/post', [BillController::class, 'post']);
                    Route::post('/bills/{billId}/void', [BillController::class, 'void']);
                    Route::post('/vendor-payments', [VendorPaymentController::class, 'store']);
                });
            });

            // Reports (their own rate limiter — expensive)
            Route::get('/reports', [ReportController::class, 'index'])->middleware(['throttle:reports', 'feature:reports,view']);
            Route::get('/reports/profit-loss', [ReportController::class, 'profitLoss'])->middleware(['throttle:reports', 'feature:reports,view']);
            Route::get('/reports/cod-reconciliation', [LogisticsReportController::class, 'codReconciliation'])->middleware(['throttle:reports', 'feature:reports,view']);
            Route::get('/reports/delivery-profitability', [LogisticsReportController::class, 'deliveryProfitability'])->middleware(['throttle:reports', 'feature:reports,view']);
            Route::get('/reports/vehicle-costs', [LogisticsReportController::class, 'vehicleCosts'])->middleware(['throttle:reports', 'feature:reports,view']);
        });

        // Chat
        Route::middleware('throttle:api-read')->group(function () {
            Route::get('/chat/conversations', [ChatController::class, 'conversations']);
            Route::get('/chat/dm/{userId}', [ChatController::class, 'dmThread']);
            Route::get('/chat/channel/{companyId}', [ChatController::class, 'channelMessages']);
        });
        Route::post('/chat/channel/{companyId}', [ChatController::class, 'sendChannelMessage'])
            ->middleware('throttle:api-write');

        // Upload & Attachments
        Route::post('/upload', [UploadController::class, 'upload'])->middleware('throttle:api-write');
        Route::get('/attachments', [UploadController::class, 'attachments'])->middleware('throttle:api-read');
        Route::delete('/attachments/{id}', [UploadController::class, 'destroy'])->middleware('throttle:api-write');
    });
});
