<?php

use App\Domain\Identity\Navigation;
use App\Http\Controllers\AccountController;
use App\Http\Controllers\ActivityController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AdminMastersController;
use App\Http\Controllers\AdminMessagesController;
use App\Http\Controllers\ApprovalController;
use App\Http\Controllers\AskController;
use App\Http\Controllers\Auth\DealerLoginController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\OtpController;
use App\Http\Controllers\ClinicalDeskController;
use App\Http\Controllers\DealerOrderController;
use App\Http\Controllers\DealerPortalController;
use App\Http\Controllers\DealerRequestController;
use App\Http\Controllers\DemoController;
use App\Http\Controllers\DoctorController;
use App\Http\Controllers\EventController;
use App\Http\Controllers\FollowUpController;
use App\Http\Controllers\ForecastController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\LeadController;
use App\Http\Controllers\LibraryController;
use App\Http\Controllers\MyNotificationsController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\NotYetPostedController;
use App\Http\Controllers\OpportunityController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\QuoteController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SerialController;
use App\Http\Controllers\SiteQrController;
use App\Http\Controllers\StewardController;
use App\Http\Controllers\TargetController;
use App\Http\Controllers\TenderController;
use App\Http\Controllers\TodayController;
use App\Http\Controllers\ToumaiController;
use App\Http\Controllers\UniverseController;
use App\Http\Controllers\VisitPlanController;
use App\Http\Controllers\Webhooks\WhatsAppWebhookController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

// Sign-in (docs/SPEC.md section 3.4)
Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->name('login.store');
    // dealers: separate sign-in, code to the registered mobile (section 3.4)
    Route::get('/dealer/login', [DealerLoginController::class, 'create'])->name('dealer.login');
    Route::post('/dealer/login', [DealerLoginController::class, 'store'])->name('dealer.login.store');
});

Route::middleware('auth')->group(function () {
    Route::get('/verify', [OtpController::class, 'show'])->name('otp.show');
    Route::post('/verify', [OtpController::class, 'verify'])->middleware('throttle:10,1')->name('otp.verify');
    Route::post('/verify/resend', [OtpController::class, 'resend'])->middleware('throttle:6,1')->name('otp.resend');
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');
});

// A Library item shared with a doctor (section 23.6): no sign-in, until the link expires
Route::get('/s/{token}', [LibraryController::class, 'shared'])->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:30,1')->name('library.shared');

// WhatsApp Business delivery statuses [decision D14] (docs/SPEC.md section 17): checked by signature, not by sign-in
Route::get('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'verify'])->middleware('throttle:30,1')->name('webhooks.whatsapp.verify');
Route::post('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'receive'])->middleware('throttle:600,1')->name('webhooks.whatsapp');

// The app: password and SMS code both passed
Route::middleware(['auth', 'two-factor', 'portal'])->group(function () {
    Route::get('/', [HomeController::class, 'index'])->name('home.index');

    // Activities (docs/SPEC.md section 14)
    Route::get('/activities', [ActivityController::class, 'index'])->name('activities.index');
    Route::get('/activities/{activity}', [ActivityController::class, 'show'])->whereNumber('activity')->name('activities.show');
    Route::middleware('sales.write')->group(function () {
        Route::post('/activities', [ActivityController::class, 'store'])->name('activities.store');
        Route::post('/activities/{activity}/complete', [ActivityController::class, 'complete'])->whereNumber('activity')->name('activities.complete');
        Route::post('/activities/{activity}/reschedule', [ActivityController::class, 'reschedule'])->whereNumber('activity')->name('activities.reschedule');
        Route::post('/activities/{activity}/cancel', [ActivityController::class, 'cancel'])->whereNumber('activity')->name('activities.cancel');
    });
    Route::get('/notifications/{id}', [NotificationController::class, 'open'])->name('notifications.open');
    Route::get('/my-notifications', [MyNotificationsController::class, 'show'])->name('my-notifications.show');

    // Ask TEKAI (docs/SPEC.md section 17)
    Route::get('/ask', [AskController::class, 'page'])->name('ask.page');
    Route::get('/ask/answer', [AskController::class, 'answer'])->middleware('throttle:30,1')->name('ask.answer');

    // Follow-up drafts (docs/SPEC.md section 14)
    Route::get('/follow-ups', [FollowUpController::class, 'index'])->name('follow-ups.index');
    Route::middleware('sales.write')->group(function () {
        Route::post('/follow-ups/{draft}/send', [FollowUpController::class, 'send'])->whereNumber('draft')->name('follow-ups.send');
        Route::post('/follow-ups/{draft}/dismiss', [FollowUpController::class, 'dismiss'])->whereNumber('draft')->name('follow-ups.dismiss');
    });
    Route::put('/my-notifications', [MyNotificationsController::class, 'update'])->name('my-notifications.update');
    Route::put('/my-notifications/digest', [MyNotificationsController::class, 'digest'])->name('my-notifications.digest');

    // The field app's Today and Sync, offline (section 14)
    Route::get('/today', [TodayController::class, 'index'])->name('today.index');
    Route::get('/today/pack', [TodayController::class, 'pack'])->name('today.pack');
    Route::get('/today/sync', [TodayController::class, 'syncScreen'])->name('today.sync');
    Route::post('/today/sync', [TodayController::class, 'sync'])->middleware(['sales.write', 'throttle:120,1'])->name('today.push');

    // Admin (section 23.8): Admin only; every change is audited
    Route::middleware('admin')->prefix('admin')->group(function () {
        Route::get('/', [AdminController::class, 'users'])->name('admin.index');
        Route::post('/users', [AdminController::class, 'storeUser'])->name('admin.users.store');
        Route::put('/users/{user}', [AdminController::class, 'updateUser'])->whereNumber('user')->name('admin.users.update');
        Route::post('/users/{user}/password', [AdminController::class, 'resetPassword'])->whereNumber('user')->name('admin.users.password');
        Route::get('/picklists', [AdminController::class, 'picklists'])->name('admin.picklists');
        Route::post('/picklists', [AdminController::class, 'addValue'])->name('admin.picklists.add');
        Route::put('/picklists/{lookup}', [AdminController::class, 'updateValue'])->whereNumber('lookup')->name('admin.picklists.update');
        Route::get('/audit', [AdminController::class, 'audit'])->name('admin.audit');
        Route::get('/bands', [AdminMastersController::class, 'bands'])->name('admin.bands');
        Route::put('/bands/{principal}', [AdminMastersController::class, 'saveBands'])->whereNumber('principal')->name('admin.bands.save');
        Route::get('/approvals', [AdminMastersController::class, 'matrix'])->name('admin.matrix');
        Route::get('/catalog', [AdminMastersController::class, 'catalog'])->name('admin.catalog');
        Route::put('/catalog/{item}', [AdminMastersController::class, 'updateItem'])->where('item', '[A-Za-z0-9\-_.\/]{1,50}')->name('admin.catalog.update');
        Route::get('/settings', [AdminMastersController::class, 'settings'])->name('admin.settings');
        Route::put('/settings/{key}', [AdminMastersController::class, 'saveSetting'])->where('key', '[a-z_]{1,60}')->name('admin.settings.save');
        Route::get('/messages', [AdminMessagesController::class, 'index'])->name('admin.messages');
        Route::post('/messages/templates', [AdminMessagesController::class, 'store'])->name('admin.messages.store');
        Route::put('/messages/templates/{template}', [AdminMessagesController::class, 'update'])->whereNumber('template')->name('admin.messages.update');
        Route::put('/messages/templates/{template}/approval', [AdminMessagesController::class, 'approve'])->whereNumber('template')->name('admin.messages.approve');
        Route::post('/messages/templates/{template}/test', [AdminMessagesController::class, 'test'])->whereNumber('template')->name('admin.messages.test');
    });

    // My clinical desk and Clinical visit plans (section 23.7)
    Route::get('/clinical', [ClinicalDeskController::class, 'index'])->name('clinical-desk.index');
    Route::get('/clinical/visit-plans', [VisitPlanController::class, 'index'])->name('clinical-visit-plans.index');
    Route::middleware('sales.write')->group(function () {
        Route::post('/clinical/skills', [ClinicalDeskController::class, 'skill'])->name('clinical-desk.skill');
        Route::post('/clinical/trainings', [ClinicalDeskController::class, 'storeTraining'])->name('clinical-desk.training');
        Route::put('/clinical/trainings/{training}', [ClinicalDeskController::class, 'updateTraining'])->whereNumber('training')->name('clinical-desk.training.update');
        Route::post('/clinical/equipment/{card}/usage', [ClinicalDeskController::class, 'usage'])->whereNumber('card')->name('clinical-desk.usage');
    });

    // Tenders (section 23.4)
    Route::get('/tenders', [TenderController::class, 'index'])->name('tenders.index');
    Route::get('/tenders/{tender}', [TenderController::class, 'show'])->whereNumber('tender')->name('tenders.show');
    Route::middleware('sales.write')->group(function () {
        Route::post('/tenders', [TenderController::class, 'store'])->name('tenders.store');
        Route::put('/tenders/{tender}', [TenderController::class, 'update'])->whereNumber('tender')->name('tenders.update');
        Route::post('/tenders/{tender}/recommend', [TenderController::class, 'recommend'])->whereNumber('tender')->name('tenders.recommend');
        Route::post('/tenders/{tender}/decide', [TenderController::class, 'decide'])->whereNumber('tender')->name('tenders.decide');
        Route::post('/tenders/{tender}/move', [TenderController::class, 'move'])->whereNumber('tender')->name('tenders.move');
        Route::post('/tenders/{tender}/emd', [TenderController::class, 'emd'])->whereNumber('tender')->name('tenders.emd');
        Route::post('/tenders/{tender}/clauses', [TenderController::class, 'clauses'])->whereNumber('tender')->name('tenders.clauses');
        Route::match(['put', 'delete'], '/tenders/{tender}/clauses/{clause}', [TenderController::class, 'clause'])->whereNumber(['tender', 'clause'])->name('tenders.clause');
        Route::post('/tenders/{tender}/log', [TenderController::class, 'logEntry'])->whereNumber('tender')->name('tenders.log');
        Route::put('/tenders/{tender}/log/{entry}', [TenderController::class, 'logEntry'])->whereNumber(['tender', 'entry'])->name('tenders.log.update');
        Route::post('/tenders/{tender}/opportunity', [TenderController::class, 'link'])->whereNumber('tender')->name('tenders.link');
    });

    // Universe, the market master (section 23.2). Fit rules are Admin's, checked in the controller.
    Route::get('/universe', [UniverseController::class, 'index'])->name('universe.index');
    // the steward queue: duplicate hospitals and doctors (section 23.5); Admin, Sales Support, NSM
    Route::get('/universe/steward', [StewardController::class, 'index'])->name('universe.steward');
    Route::post('/universe/steward/merge', [StewardController::class, 'merge'])->name('universe.steward.merge');
    Route::post('/universe/steward/different', [StewardController::class, 'dismiss'])->name('universe.steward.dismiss');
    Route::get('/universe/fit-rules', [UniverseController::class, 'rules'])->name('universe.rules');
    Route::post('/universe/fit-rules/{principal}', [UniverseController::class, 'saveRule'])->whereNumber('principal')->name('universe.rules.save');
    Route::get('/universe/{account}', [UniverseController::class, 'show'])->whereNumber('account')->name('universe.show');
    Route::post('/universe/segments', [UniverseController::class, 'saveSegment'])->name('universe.segments.save');
    Route::delete('/universe/segments/{segment}', [UniverseController::class, 'deleteSegment'])->whereNumber('segment')->name('universe.segments.delete');
    Route::middleware('sales.write')->group(function () {
        Route::post('/universe/{account}/procedures', [UniverseController::class, 'procedure'])->whereNumber('account')->name('universe.procedure');
        Route::post('/universe/{account}/installs', [UniverseController::class, 'install'])->whereNumber('account')->name('universe.install');
        Route::delete('/universe/{account}/installs/{install}', [UniverseController::class, 'removeInstall'])->whereNumber(['account', 'install'])->name('universe.install.remove');
        Route::post('/universe/{account}/verify', [UniverseController::class, 'verify'])->whereNumber('account')->name('universe.verify');
    });

    // Library (section 23.6). Keeping it (add, new version, retire) is for Admin, Marketing and Sales Support,
    // checked in the controller: it is not a sales write, so Admin may do it.
    Route::get('/library', [LibraryController::class, 'index'])->name('library.index');
    Route::get('/library/{item}', [LibraryController::class, 'show'])->whereNumber('item')->name('library.show');
    Route::get('/library/{item}/file', [LibraryController::class, 'file'])->whereNumber('item')->name('library.file');
    Route::get('/library/doctors', [LibraryController::class, 'doctors'])->name('library.doctors');
    Route::post('/library', [LibraryController::class, 'store'])->name('library.store');
    Route::post('/library/{item}/versions', [LibraryController::class, 'version'])->whereNumber('item')->name('library.version');
    Route::post('/library/{item}/retire', [LibraryController::class, 'retire'])->whereNumber('item')->name('library.retire');
    Route::post('/library/{item}/pin', [LibraryController::class, 'pin'])->whereNumber('item')->name('library.pin');
    Route::delete('/library/{item}/pin', [LibraryController::class, 'pin'])->whereNumber('item')->name('library.unpin');
    Route::post('/library/{item}/share', [LibraryController::class, 'share'])->whereNumber('item')->middleware('sales.write')->name('library.share');

    // Visit plans: week plan, approval, check-in (sections 14 and 23.7)
    Route::get('/visit-plans', [VisitPlanController::class, 'index'])->name('visit-plans.index');
    Route::get('/visit-plans/{plan}', [VisitPlanController::class, 'show'])->whereNumber('plan')->name('visit-plans.show');
    Route::get('/visit-plans/accounts', [VisitPlanController::class, 'accounts'])->name('visit-plans.accounts');
    Route::middleware('sales.write')->group(function () {
        Route::post('/visit-plans/visits', [VisitPlanController::class, 'add'])->name('visit-plans.add');
        Route::delete('/visit-plans/visits/{activity}', [VisitPlanController::class, 'remove'])->whereNumber('activity')->name('visit-plans.remove');
        Route::post('/visit-plans/{plan}/submit', [VisitPlanController::class, 'submit'])->whereNumber('plan')->name('visit-plans.submit');
        Route::post('/visit-plans/{plan}/decide', [VisitPlanController::class, 'decide'])->whereNumber('plan')->name('visit-plans.decide');
        Route::post('/visits/unplanned', [VisitPlanController::class, 'unplanned'])->name('visit-plans.unplanned');
        Route::post('/activities/{activity}/check-in', [VisitPlanController::class, 'checkIn'])->whereNumber('activity')->name('activities.check-in');
    });

    // Leads (docs/SPEC.md section 7.1)
    Route::get('/leads', [LeadController::class, 'index'])->name('leads.index');
    Route::get('/leads/{lead}', [LeadController::class, 'show'])->whereNumber('lead')->name('leads.show');
    Route::middleware('sales.write')->group(function () {
        Route::get('/leads/new', [LeadController::class, 'create'])->name('leads.create');
        Route::post('/leads', [LeadController::class, 'store'])->name('leads.store');
        Route::post('/leads/{lead}/move', [LeadController::class, 'move'])->whereNumber('lead')->name('leads.move');
        Route::post('/leads/{lead}/assign', [LeadController::class, 'assign'])->whereNumber('lead')->name('leads.assign');
        Route::put('/leads/{lead}/profile', [LeadController::class, 'updateProfile'])->whereNumber('lead')->name('leads.profile');
        Route::post('/leads/{lead}/transfer', [LeadController::class, 'requestTransfer'])->whereNumber('lead')->name('leads.transfer');
        Route::post('/lead-transfers/{transfer}', [LeadController::class, 'decideTransfer'])->whereNumber('transfer')->name('leads.transfer.decide');
        Route::post('/leads/{lead}/route', [LeadController::class, 'route'])->whereNumber('lead')->name('leads.route');
    });

    // Accounts (docs/SPEC.md section 8.1)
    Route::get('/accounts', [AccountController::class, 'index'])->name('accounts.index');
    Route::get('/accounts/{account}', [AccountController::class, 'show'])->whereNumber('account')->name('accounts.show');
    Route::post('/accounts/{account}/summary', [AccountController::class, 'summarise'])->whereNumber('account')->middleware('throttle:20,1')->name('accounts.summary');
    Route::get('/accounts/{account}/site-qr', [SiteQrController::class, 'sheet'])->whereNumber('account')->name('accounts.site-qr');
    Route::post('/accounts/{account}/site-qr', [SiteQrController::class, 'reissue'])->whereNumber('account')->name('accounts.site-qr.reissue');
    // scanning a hospital's site QR (section 14)
    Route::get('/c/{token}', [SiteQrController::class, 'show'])->where('token', '[A-Za-z0-9]{32}')->name('site.show');
    Route::post('/c/{token}', [SiteQrController::class, 'checkIn'])->where('token', '[A-Za-z0-9]{32}')->middleware(['sales.write', 'throttle:30,1'])->name('site.check-in');
    Route::middleware('sales.write')->group(function () {
        Route::get('/accounts/new', [AccountController::class, 'create'])->name('accounts.create');
        Route::post('/accounts', [AccountController::class, 'store'])->name('accounts.store');
        Route::get('/accounts/{account}/edit', [AccountController::class, 'edit'])->whereNumber('account')->name('accounts.edit');
        Route::put('/accounts/{account}', [AccountController::class, 'update'])->whereNumber('account')->name('accounts.update');
        Route::post('/accounts/{account}/sap-link', [AccountController::class, 'linkSap'])->whereNumber('account')->name('accounts.sap-link');
        Route::post('/accounts/{account}/departments', [AccountController::class, 'storeDepartment'])->whereNumber('account')->name('accounts.departments.store');
        Route::put('/accounts/{account}/departments/{department}', [AccountController::class, 'updateDepartment'])->whereNumber(['account', 'department'])->name('accounts.departments.update');
        Route::delete('/accounts/{account}/departments/{department}', [AccountController::class, 'destroyDepartment'])->whereNumber(['account', 'department'])->name('accounts.departments.destroy');
    });

    // Doctors (docs/SPEC.md sections 8.1 and 23.3)
    Route::get('/doctors', [DoctorController::class, 'index'])->name('doctors.index');
    Route::get('/doctors/{doctor}', [DoctorController::class, 'show'])->whereNumber('doctor')->name('doctors.show');
    Route::middleware('sales.write')->group(function () {
        Route::post('/accounts/{account}/doctors', [DoctorController::class, 'store'])->whereNumber('account')->name('accounts.doctors.store');
        Route::post('/accounts/{account}/doctors/link', [DoctorController::class, 'link'])->whereNumber('account')->name('accounts.doctors.link');
        Route::delete('/accounts/{account}/doctors/{doctor}', [DoctorController::class, 'unlink'])->whereNumber(['account', 'doctor'])->name('accounts.doctors.unlink');
        Route::put('/doctors/{doctor}', [DoctorController::class, 'update'])->whereNumber('doctor')->name('doctors.update');
        Route::post('/doctors/{doctor}/primary/{account}', [DoctorController::class, 'makePrimary'])->whereNumber(['doctor', 'account'])->name('doctors.primary');
        Route::post('/doctors/{doctor}/consents', [DoctorController::class, 'recordConsent'])->whereNumber('doctor')->name('doctors.consents.store');
    });

    // Opportunities, stages A to F (docs/SPEC.md sections 7.3 and 7.5)
    Route::get('/opportunities', [OpportunityController::class, 'index'])->name('opportunities.index');
    Route::get('/opportunities/{opportunity}', [OpportunityController::class, 'show'])->whereNumber('opportunity')->name('opportunities.show');
    Route::get('/opportunities/robotic-report', [OpportunityController::class, 'roboticReport'])->name('opportunities.robotic-report');
    Route::middleware('sales.write')->group(function () {
        Route::get('/opportunities/new', [OpportunityController::class, 'create'])->name('opportunities.create');
        Route::post('/opportunities', [OpportunityController::class, 'store'])->name('opportunities.store');
        Route::get('/opportunities/{opportunity}/edit', [OpportunityController::class, 'edit'])->whereNumber('opportunity')->name('opportunities.edit');
        Route::put('/opportunities/{opportunity}', [OpportunityController::class, 'update'])->whereNumber('opportunity')->name('opportunities.update');
        Route::post('/opportunities/{opportunity}/move', [OpportunityController::class, 'move'])->whereNumber('opportunity')->name('opportunities.move');
        Route::put('/opportunities/{opportunity}/robotic', [OpportunityController::class, 'saveRobotic'])->whereNumber('opportunity')->name('opportunities.robotic');
    });

    // Quotations (docs/SPEC.md section 9)
    Route::get('/quotations', [QuoteController::class, 'index'])->name('quotations.index');
    Route::get('/quotations/{version}', [QuoteController::class, 'show'])->whereNumber('version')->name('quotations.show');
    Route::get('/quotations/{version}/items', [QuoteController::class, 'items'])->whereNumber('version')->name('quotations.items');
    Route::get('/quotations/{version}/print', [QuoteController::class, 'print'])->whereNumber('version')->name('quotations.print');
    Route::get('/approvals', [ApprovalController::class, 'index'])->name('approvals.index');
    Route::middleware('sales.write')->group(function () {
        Route::post('/opportunities/{opportunity}/quotations', [QuoteController::class, 'store'])->whereNumber('opportunity')->name('quotations.store');
        Route::put('/quotations/{version}', [QuoteController::class, 'update'])->whereNumber('version')->name('quotations.update');
        Route::post('/quotations/{version}/submit', [QuoteController::class, 'submit'])->whereNumber('version')->name('quotations.submit');
        Route::post('/quotations/{version}/issue', [QuoteController::class, 'issue'])->whereNumber('version')->name('quotations.issue');
        Route::post('/approvals/{version}', [ApprovalController::class, 'decide'])->whereNumber('version')->name('approvals.decide');
    });

    // Changes on their way to SAP (docs/SPEC.md section 6)
    // Customer PO to sales order (sections 8.2, 13)
    Route::get('/orders', [OrderController::class, 'index'])->name('orders.index');
    Route::get('/orders/{order}', [OrderController::class, 'show'])->whereNumber('order')->name('orders.show');
    Route::get('/orders/{order}/po-file', [OrderController::class, 'poFile'])->whereNumber('order')->name('orders.po-file');
    Route::get('/customer-requests/{customerRequest}/{kind}-file', [OrderController::class, 'customerFile'])->whereNumber('customerRequest')->whereIn('kind', ['gst', 'pan'])->name('orders.customer-file');
    Route::middleware('sales.write')->group(function () {
        Route::get('/opportunities/{opportunity}/order/new', [OrderController::class, 'create'])->whereNumber('opportunity')->name('orders.create');
        Route::post('/opportunities/{opportunity}/orders', [OrderController::class, 'store'])->whereNumber('opportunity')->name('orders.store');
        Route::post('/orders/{order}/customer', [OrderController::class, 'resendCustomer'])->whereNumber('order')->name('orders.customer');
        Route::post('/orders/{order}/hold', [OrderController::class, 'decideHold'])->whereNumber('order')->name('orders.hold');
        Route::post('/customer-requests/{customerRequest}/decide', [OrderController::class, 'decideCustomer'])->whereNumber('customerRequest')->name('orders.customer-decide');
    });

    // Dealer orders and end-user POs (section 12)
    Route::get('/dealer-orders', [DealerOrderController::class, 'index'])->name('dealer-orders.index');
    Route::get('/dealer-orders/{order}', [DealerOrderController::class, 'show'])->whereNumber('order')->name('dealer-orders.show');
    Route::get('/dealer-orders/{order}/po-file', [DealerOrderController::class, 'poFile'])->whereNumber('order')->name('dealer-orders.po-file');
    Route::get('/dealer-orders/items', [DealerOrderController::class, 'items'])->name('dealer-orders.items');
    Route::get('/end-user-pos/{po}', [DealerOrderController::class, 'showPo'])->whereNumber('po')->name('dealer-orders.po');
    Route::get('/end-user-pos/{po}/po-file', [DealerOrderController::class, 'poFileOfEndUser'])->whereNumber('po')->name('dealer-orders.po-file-end-user');
    Route::middleware('sales.write')->group(function () {
        Route::get('/dealer-orders/new', [DealerOrderController::class, 'create'])->name('dealer-orders.create');
        Route::post('/dealer-orders', [DealerOrderController::class, 'store'])->name('dealer-orders.store');
        Route::get('/dealer-orders/{order}/edit', [DealerOrderController::class, 'edit'])->whereNumber('order')->name('dealer-orders.edit');
        Route::post('/dealer-orders/{order}', [DealerOrderController::class, 'update'])->whereNumber('order')->name('dealer-orders.update');
        Route::post('/dealer-orders/{order}/decide', [DealerOrderController::class, 'decide'])->whereNumber('order')->name('dealer-orders.decide');
        Route::post('/dealer-orders/{order}/hold', [DealerOrderController::class, 'hold'])->whereNumber('order')->name('dealer-orders.hold');
        Route::get('/end-user-pos/new', [DealerOrderController::class, 'createPo'])->name('dealer-orders.po-create');
        Route::post('/end-user-pos', [DealerOrderController::class, 'storePo'])->name('dealer-orders.po-store');
        Route::post('/end-user-pos/{po}/lines/{line}/link', [DealerOrderController::class, 'link'])->whereNumber(['po', 'line'])->name('dealer-orders.link');
        Route::delete('/dealer-order-links/{link}', [DealerOrderController::class, 'unlink'])->whereNumber('link')->name('dealer-orders.unlink');
    });

    // Dealer portal (section 12): a dealer reaches only these and its own orders (KeepDealersInPortal)
    Route::middleware('dealer')->group(function () {
        Route::get('/dealer', [DealerPortalController::class, 'home'])->name('dealer-home.index');
        Route::get('/dealer/prices', [DealerPortalController::class, 'prices'])->name('price-list.index');
        Route::get('/dealer/orders', [DealerOrderController::class, 'index'])->name('dealer-pos.index');
        Route::get('/dealer/leads', [DealerRequestController::class, 'leads'])->name('dealer-leads.index');
        Route::post('/dealer/leads', [DealerRequestController::class, 'storeLead'])->name('dealer-leads.store');
    });

    // Secondary sales and service requests: sent by dealers, handled by Healthware (section 12)
    Route::get('/secondary-sales', [DealerRequestController::class, 'sales'])->name('secondary-sales.index');
    Route::get('/service-requests', [DealerRequestController::class, 'services'])->name('service-requests.index');
    Route::get('/service-requests/{service}', [DealerRequestController::class, 'showService'])->whereNumber('service')->name('service-requests.show');
    Route::middleware('sales.write')->group(function () {
        Route::post('/secondary-sales', [DealerRequestController::class, 'storeSale'])->name('secondary-sales.store');
        Route::post('/secondary-sales/{sale}/decide', [DealerRequestController::class, 'decideSale'])->whereNumber('sale')->name('secondary-sales.decide');
        Route::post('/service-requests', [DealerRequestController::class, 'storeService'])->name('service-requests.store');
        Route::post('/service-requests/{service}/move', [DealerRequestController::class, 'moveService'])->whereNumber('service')->name('service-requests.move');
    });

    // Serial traceability and installations (section 12)
    Route::get('/serials', [SerialController::class, 'index'])->name('serials.index');
    Route::get('/installations/{installation}/report', [SerialController::class, 'report'])->whereNumber('installation')->name('serials.report');
    Route::middleware('sales.write')->group(function () {
        Route::post('/dealer-orders/{order}/serials/{card}/allocate', [SerialController::class, 'allocate'])->whereNumber(['order', 'card'])->name('serials.allocate');
        Route::delete('/serial-allocations/{allocation}', [SerialController::class, 'unallocate'])->whereNumber('allocation')->name('serials.unallocate');
        Route::post('/dealer-orders/{order}/serials/{card}/install', [SerialController::class, 'installDealer'])->whereNumber(['order', 'card'])->name('serials.install-dealer');
        Route::post('/orders/{order}/serials/{card}/install', [SerialController::class, 'installDirect'])->whereNumber(['order', 'card'])->name('serials.install-direct');
    });

    // Toumai programme after a robotic sale (section 23.5)
    Route::get('/toumai', [ToumaiController::class, 'index'])->name('toumai.index');
    Route::get('/toumai/{programme}', [ToumaiController::class, 'show'])->whereNumber('programme')->name('toumai.show');
    Route::middleware('sales.write')->group(function () {
        Route::post('/toumai/{programme}/cae', [ToumaiController::class, 'cae'])->whereNumber('programme')->name('toumai.cae');
        Route::put('/toumai/{programme}/site', [ToumaiController::class, 'site'])->whereNumber('programme')->name('toumai.site');
        Route::post('/toumai/{programme}/step', [ToumaiController::class, 'step'])->whereNumber('programme')->name('toumai.step');
        Route::post('/toumai/{programme}/instruments', [ToumaiController::class, 'instrument'])->whereNumber('programme')->name('toumai.instrument');
        Route::post('/toumai/{programme}/cases', [ToumaiController::class, 'case'])->whereNumber('programme')->name('toumai.case');
    });

    // Reports (section 16)
    Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
    Route::get('/reports/{code}', [ReportController::class, 'show'])->where('code', '[RT]\d{2}')->name('reports.show');
    Route::get('/reports/{code}/excel', [ReportController::class, 'export'])->where('code', '[RT]\d{2}')->name('reports.export');
    Route::get('/reports/{code}/print', [ReportController::class, 'print'])->where('code', '[RT]\d{2}')->name('reports.print');
    Route::post('/reports/{code}/subscribe', [ReportController::class, 'subscribe'])->where('code', '[RT]\d{2}')->name('reports.subscribe');
    Route::delete('/report-subscriptions/{subscription}', [ReportController::class, 'unsubscribe'])->whereNumber('subscription')->name('reports.unsubscribe');
    Route::get('/report-pushes/{push}', [ReportController::class, 'pushed'])->whereNumber('push')->name('reports.pushed');

    // Targets and achievement (section 15)
    Route::get('/targets', [TargetController::class, 'index'])->name('targets.index');
    Route::middleware('sales.write')->group(function () {
        Route::get('/targets/{user}/{month}', [TargetController::class, 'edit'])->whereNumber('user')->name('targets.edit');
        Route::put('/targets/{user}/{month}', [TargetController::class, 'update'])->whereNumber('user')->name('targets.update');
        Route::post('/targets/lock', [TargetController::class, 'lock'])->name('targets.lock');
    });

    // Marketing events (section 7.2)
    Route::get('/events', [EventController::class, 'index'])->name('events.index');
    Route::get('/events/{event}', [EventController::class, 'show'])->whereNumber('event')->name('events.show');
    Route::get('/events/lead-file', [EventController::class, 'template'])->name('events.template');
    Route::get('/events/{event}/uploads/{upload}/rejected', [EventController::class, 'rejected'])->whereNumber(['event', 'upload'])->name('events.rejected');
    Route::middleware('sales.write')->group(function () {
        Route::get('/events/new', [EventController::class, 'create'])->name('events.create');
        Route::post('/events', [EventController::class, 'store'])->name('events.store');
        Route::get('/events/{event}/edit', [EventController::class, 'edit'])->whereNumber('event')->name('events.edit');
        Route::put('/events/{event}', [EventController::class, 'update'])->whereNumber('event')->name('events.update');
        Route::post('/events/{event}/uploads', [EventController::class, 'upload'])->whereNumber('event')->name('events.upload');
    });

    // Forecast for principal POs (section 10)
    Route::get('/forecast', [ForecastController::class, 'index'])->name('forecast.index');
    Route::post('/forecast/status', [ForecastController::class, 'setStatus'])->middleware('sales.write')->name('forecast.status');

    // Demos (section 11)
    Route::get('/demos', [DemoController::class, 'index'])->name('demos.index');
    Route::get('/clinical/demos', [DemoController::class, 'index'])->name('clinical-demos.index');
    Route::get('/demos/{demo}', [DemoController::class, 'show'])->whereNumber('demo')->name('demos.show');
    Route::get('/pcpndt-documents/{document}', [DemoController::class, 'pcpndtDocument'])->whereNumber('document')->name('demos.pcpndt.document');
    Route::middleware('sales.write')->group(function () {
        Route::get('/opportunities/{opportunity}/demos/new', [DemoController::class, 'create'])->whereNumber('opportunity')->name('demos.create');
        Route::post('/opportunities/{opportunity}/demos', [DemoController::class, 'store'])->whereNumber('opportunity')->name('demos.store');
        Route::post('/demos/{demo}/approve', [DemoController::class, 'approve'])->whereNumber('demo')->name('demos.approve');
        Route::post('/demos/{demo}/reject', [DemoController::class, 'reject'])->whereNumber('demo')->name('demos.reject');
        Route::post('/demos/{demo}/cancel', [DemoController::class, 'cancel'])->whereNumber('demo')->name('demos.cancel');
        Route::post('/demos/{demo}/extend', [DemoController::class, 'extend'])->whereNumber('demo')->name('demos.extend');
        Route::post('/demos/{demo}/extension', [DemoController::class, 'decideExtension'])->whereNumber('demo')->name('demos.extension');
        Route::post('/demos/{demo}/pcpndt/documents', [DemoController::class, 'uploadPcpndt'])->whereNumber('demo')->name('demos.pcpndt.upload');
        Route::post('/demos/{demo}/pcpndt/clear', [DemoController::class, 'clearPcpndt'])->whereNumber('demo')->name('demos.pcpndt.clear');
        Route::post('/demos/{demo}/dispatch', [DemoController::class, 'dispatch'])->whereNumber('demo')->name('demos.dispatch');
        Route::post('/demos/{demo}/arrive', [DemoController::class, 'arrive'])->whereNumber('demo')->name('demos.arrive');
        Route::post('/demos/{demo}/return', [DemoController::class, 'receive'])->whereNumber('demo')->name('demos.return');
        Route::post('/demos/{demo}/feedback', [DemoController::class, 'feedback'])->whereNumber('demo')->name('demos.feedback');
        Route::post('/demos/{demo}/close', [DemoController::class, 'close'])->whereNumber('demo')->name('demos.close');
    });

    Route::get('/not-yet-posted', [NotYetPostedController::class, 'index'])->name('not-yet-posted.index');
    Route::post('/not-yet-posted/{item}/repost', [NotYetPostedController::class, 'repost'])->name('not-yet-posted.repost');

    // A menu entry whose module is not built yet. Unknown keys are 404.
    Route::get('/coming-soon/{key}', function (string $key) {
        $label = Navigation::label($key) ?? abort(404);

        return Inertia::render('ComingSoon', ['label' => $label]);
    })->where('key', '[a-z-]+')->name('coming-soon');
});
