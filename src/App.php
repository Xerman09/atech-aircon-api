<?php
declare(strict_types=1);

namespace App;

use App\Audit\AuditLogger;
use App\Auth\AuthContext as Role;
use App\Auth\AuthService;
use App\Auth\Guard;
use App\Auth\TokenService;
use App\Config\Env;
use App\Controllers\AuthController;
use App\Controllers\BusinessController;
use App\Controllers\CustomerController;
use App\Controllers\CustomerUnitController;
use App\Controllers\DashboardController;
use App\Controllers\DirectoryController;
use App\Controllers\ExpenseController;
use App\Controllers\HealthController;
use App\Controllers\InquiryController;
use App\Controllers\InvoiceController;
use App\Controllers\PaymentController;
use App\Controllers\PlanController;
use App\Controllers\PublicInquiryController;
use App\Controllers\GeoController;
use App\Controllers\RegistrationController;
use App\Controllers\ReportController;
use App\Controllers\ServiceLogController;
use App\Controllers\SubscriptionBillingController;
use App\Controllers\SubscriptionReminderController;
use App\Controllers\SuperAdminController;
use App\Billing\SubscriptionReminderService;
use App\Mail\MailerFactory;
use App\Registration\RegistrationService;
use App\Security\BotVerifier;
use App\Security\TurnstileVerifier;
use App\Http\Cors;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Http\Router;
use App\Security\RateLimiter;
use App\Support\NominatimGeocoder;
use App\Support\ReverseGeocoder;
use Closure;
use PDO;
use Throwable;

/** Composition root: wires services, registers routes, and turns every outcome into a JSON envelope. */
final class App
{
    private ?PDO $pdo = null;
    private ?Router $router = null;
    private ?Guard $guard = null;
    private readonly Cors $cors;

    /** @param Closure(): PDO $connect lazy so /health can report a DB outage instead of crashing */
    public function __construct(private readonly Closure $connect, private readonly string $basePath, private ?BotVerifier $bot = null, private ?ReverseGeocoder $geocoder = null)
    {
        $this->geocoder ??= new NominatimGeocoder(
            (string) Env::get('NOMINATIM_URL', 'https://nominatim.openstreetmap.org'),
            (string) Env::get('GEOCODER_USER_AGENT', 'ATechAircon/1.0 (+https://aircon-atech.vercel.app)'),
        );
        $this->bot ??= new TurnstileVerifier((string) Env::get('TURNSTILE_SECRET_KEY', ''));
        $this->cors = Cors::fromCsv(
            (string) Env::get('CORS_ALLOWED_ORIGINS', 'https://aircon-atech.vercel.app,https://aircon-atech-app.vercel.app,https://aircon.atech.com'),
            (string) Env::get('CORS_ALLOWED_SUFFIXES', '.aircon.atech.com'),
        );
    }

    public function handle(Request $request): Response
    {
        $origin = $request->header('origin');
        if ($request->method === 'OPTIONS') {
            $response = Response::noContent();
            foreach ($this->cors->headersFor($origin, true) as $k => $v) {
                $response->withHeader($k, $v);
            }
            return $this->finalize($response, $request);
        }
        try {
            $response = $this->router()->dispatch($request);
        } catch (HttpException $e) {
            $response = Response::error($e->status, $e->errorCode, $e->getMessage(), $e->details, $request->requestId);
            if ($e->status === 429 && isset($e->details['retry_after'])) {
                $response->withHeader('Retry-After', (string) $e->details['retry_after']);
            }
        } catch (Throwable $e) {
            $this->logException($e, $request);
            $response = Response::error(500, 'server_error', 'An unexpected error occurred.', [], $request->requestId);
        }
        foreach ($this->cors->headersFor($origin, false) as $k => $v) {
            $response->withHeader($k, $v);
        }
        return $this->finalize($response, $request);
    }

    private function finalize(Response $response, Request $request): Response
    {
        $response->withHeader('X-Request-ID', $request->requestId)
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'");
        if (!isset($response->headers['Cache-Control'])) {
            $response->withHeader('Cache-Control', 'no-store');
        }
        if (Env::get('APP_ENV', 'development') === 'production') {
            $response->withHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }
        return $response;
    }

    public function pdo(): PDO
    {
        return $this->pdo ??= ($this->connect)();
    }

    public function guard(): Guard
    {
        return $this->guard ??= new Guard($this->tokens(), $this->pdo());
    }

    private function tokens(): TokenService
    {
        return new TokenService($this->pdo(), (int) Env::get('TOKEN_TTL_HOURS', '720'));
    }

    public function router(): Router
    {
        if ($this->router !== null) {
            return $this->router;
        }
        $r = new Router();
        // Controllers are built lazily so routes that do not touch the DB never open a connection.
        $lazy = fn (Closure $make, string $method): Closure => static fn (Request $req): Response => $make()->{$method}($req);
        $authCtl = fn (): AuthController => new AuthController(
            new AuthService($this->pdo(), $this->tokens(), new AuditLogger($this->pdo())),
            $this->tokens(),
            new RateLimiter($this->pdo()),
            new AuditLogger($this->pdo()),
            max(1, (int) Env::get('RATE_LIMIT_LOGIN_PER_15MIN', (string) AuthController::LOGIN_MAX_PER_WINDOW)),
        );
        $auth = fn (Request $req) => $this->guard()->authenticate()($req);
        $tenant = fn (Request $req) => $this->guard()->tenant()($req);
        $roles = fn (array $list): Closure => fn (Request $req) => $this->guard()->roles($list)($req);
        $version = trim((string) @file_get_contents($this->basePath . '/VERSION'));

        $r->get('/v1/health', $lazy(fn () => new HealthController(fn () => $this->pdo(), $this->basePath . '/storage', $version), 'show'));
        $r->post('/v1/auth/login', $lazy($authCtl, 'login'));
        $r->get('/v1/auth/me', $lazy($authCtl, 'me'), [$auth]);
        $r->post('/v1/auth/logout', $lazy($authCtl, 'logout'), [$auth]);
        $r->post('/v1/auth/logout-all', $lazy($authCtl, 'logoutAll'), [$auth]);
        $directory = fn (): DirectoryController => new DirectoryController($this->pdo(), new RateLimiter($this->pdo()));
        $r->get('/v1/public/providers', $lazy($directory, 'index'));
        $r->get('/v1/public/providers/locations', $lazy($directory, 'locations'));
        $r->get('/v1/public/businesses/{slug}', $lazy($directory, 'show'));
        $inquiryCtl = fn (): PublicInquiryController => new PublicInquiryController(
            $this->pdo(),
            new AuditLogger($this->pdo()),
            new RateLimiter($this->pdo()),
            $this->bot,
            Env::get('APP_ENV', 'development') === 'production',
            max(1, (int) Env::get('RATE_LIMIT_INQUIRY_PER_HOUR', '20')),
        );
        $r->post('/v1/public/businesses/{slug}/inquiries', $lazy($inquiryCtl, 'store'));
        $uploadDir = (string) Env::get('UPLOAD_DIR', '');
        $uploadRoot = ($uploadDir !== '' && (is_dir($uploadDir) || @is_writable(dirname($uploadDir))))
            ? $uploadDir
            : ($this->basePath . '/storage/uploads');
        $maxUploadBytes = max(1024, (int) Env::get('UPLOAD_MAX_BYTES', '5242880'));

        $registration = fn (): RegistrationController => new RegistrationController(
            new RegistrationService($this->pdo(), new AuditLogger($this->pdo())),
            new RateLimiter($this->pdo()),
            $this->bot,
            Env::get('APP_ENV', 'development') === 'production',
            max(1, (int) Env::get('RATE_LIMIT_REGISTER_PER_HOUR', '5')),
            $uploadRoot,
            $maxUploadBytes,
        );
        $r->get('/v1/public/slugs/{slug}', $lazy($registration, 'checkSlug'));
        $r->post('/v1/public/register', $lazy($registration, 'register'));
        $geo = fn (): GeoController => new GeoController($this->geocoder, new RateLimiter($this->pdo()), max(1, (int) Env::get('GEOCODER_PER_SECOND', '1')));
        $r->get('/v1/public/geo/reverse', $lazy($geo, 'reverse'));
        $businessCtl = fn (): BusinessController => new BusinessController($this->pdo(), new AuditLogger($this->pdo()), $uploadRoot, $maxUploadBytes);

        // Plan entitlements (plan_definitions.modules_json): appended after tenant scoping on every module route.
        $module = fn (string $key): Closure => fn (Request $req) => $this->guard()->module($key)($req);
        $with = static fn (array $base, Closure $check): array => [...$base, $check];
        $r->get('/v1/business', $lazy($businessCtl, 'current'), [$auth, $roles([Role::SUPER_ADMIN, Role::BUSINESS_ADMIN, Role::STAFF]), $tenant]);
        $r->patch('/v1/business/storefront', $lazy($businessCtl, 'updateStorefront'), [$auth, $roles([Role::SUPER_ADMIN, Role::BUSINESS_ADMIN]), $tenant]);
        $r->post('/v1/business/logo', $lazy($businessCtl, 'uploadLogo'), [$auth, $roles([Role::SUPER_ADMIN, Role::BUSINESS_ADMIN]), $tenant, $module('brand_customizer')]);
        $r->get('/v1/public/uploads/{business_id}/{name}.{ext}', $lazy($businessCtl, 'serveUpload'));

        $tenantAccess = [$auth, $roles([Role::SUPER_ADMIN, Role::BUSINESS_ADMIN, Role::STAFF]), $tenant];
        $tenantAdminOnly = [$auth, $roles([Role::SUPER_ADMIN, Role::BUSINESS_ADMIN]), $tenant];

        $inquiries = fn (): InquiryController => new InquiryController($this->pdo(), new AuditLogger($this->pdo()));
        $r->get('/v1/inquiries', $lazy($inquiries, 'index'), $with($tenantAccess, $module('inquiry_queue')));
        $r->patch('/v1/inquiries/{id}/status', $lazy($inquiries, 'updateStatus'), $with($tenantAccess, $module('inquiry_queue')));
        $r->post('/v1/inquiries/{id}/convert', $lazy($inquiries, 'convert'), $with($tenantAccess, $module('inquiry_queue')));

        $customers = fn (): CustomerController => new CustomerController($this->pdo(), new AuditLogger($this->pdo()));
        $r->get('/v1/customers', $lazy($customers, 'index'), $with($tenantAccess, $module('customer_crm')));
        $r->get('/v1/customers/{id}', $lazy($customers, 'show'), $with($tenantAccess, $module('customer_crm')));
        $r->post('/v1/customers', $lazy($customers, 'store'), $with($tenantAccess, $module('customer_crm')));
        $r->patch('/v1/customers/{id}', $lazy($customers, 'update'), $with($tenantAccess, $module('customer_crm')));
        $r->delete('/v1/customers/{id}', $lazy($customers, 'destroy'), $with($tenantAdminOnly, $module('customer_crm')));

        $units = fn (): CustomerUnitController => new CustomerUnitController($this->pdo(), new AuditLogger($this->pdo()));
        $r->get('/v1/customers/{customer_id}/units', $lazy($units, 'index'), $with($tenantAccess, $module('ac_registry')));
        $r->post('/v1/customers/{customer_id}/units', $lazy($units, 'store'), $with($tenantAccess, $module('ac_registry')));
        $r->get('/v1/units/{id}', $lazy($units, 'show'), $with($tenantAccess, $module('ac_registry')));
        $r->patch('/v1/units/{id}', $lazy($units, 'update'), $with($tenantAccess, $module('ac_registry')));
        $r->delete('/v1/units/{id}', $lazy($units, 'destroy'), $with($tenantAdminOnly, $module('ac_registry')));

        $services = fn (): ServiceLogController => new ServiceLogController($this->pdo(), new AuditLogger($this->pdo()));
        $r->get('/v1/service-logs', $lazy($services, 'index'), $with($tenantAccess, $module('service_history')));
        $r->get('/v1/units/{unit_id}/service-logs', $lazy($services, 'unitLogs'), $with($tenantAccess, $module('service_history')));
        $r->post('/v1/units/{unit_id}/service-logs', $lazy($services, 'store'), $with($tenantAccess, $module('service_history')));
        $r->patch('/v1/service-logs/{id}', $lazy($services, 'update'), $with($tenantAccess, $module('service_history')));
        $r->delete('/v1/service-logs/{id}', $lazy($services, 'destroy'), $with($tenantAdminOnly, $module('service_history')));

        $invoices = fn (): InvoiceController => new InvoiceController($this->pdo(), new AuditLogger($this->pdo()));
        $r->get('/v1/invoices', $lazy($invoices, 'index'), $with($tenantAccess, $module('invoicing')));
        $r->get('/v1/invoices/{id}', $lazy($invoices, 'show'), $with($tenantAccess, $module('invoicing')));
        $r->post('/v1/invoices', $lazy($invoices, 'store'), $with($tenantAccess, $module('invoicing')));
        $r->patch('/v1/invoices/{id}/status', $lazy($invoices, 'updateStatus'), $with($tenantAccess, $module('invoicing')));

        $payments = fn (): PaymentController => new PaymentController($this->pdo(), new AuditLogger($this->pdo()));
        $r->get('/v1/payments', $lazy($payments, 'index'), $with($tenantAccess, $module('ar_payments')));
        $r->get('/v1/invoices/{invoice_id}/payments', $lazy($payments, 'invoicePayments'), $with($tenantAccess, $module('ar_payments')));
        $r->post('/v1/invoices/{invoice_id}/payments', $lazy($payments, 'store'), $with($tenantAccess, $module('ar_payments')));

        $expenses = fn (): ExpenseController => new ExpenseController($this->pdo(), new AuditLogger($this->pdo()), $uploadRoot, $maxUploadBytes);
        $r->get('/v1/expenses', $lazy($expenses, 'index'), $with($tenantAccess, $module('expense_tracker')));
        $r->get('/v1/expenses/{id}', $lazy($expenses, 'show'), $with($tenantAccess, $module('expense_tracker')));
        $r->post('/v1/expenses', $lazy($expenses, 'store'), $with($tenantAccess, $module('expense_tracker')));
        $r->patch('/v1/expenses/{id}', $lazy($expenses, 'update'), $with($tenantAccess, $module('expense_tracker')));
        $r->delete('/v1/expenses/{id}', $lazy($expenses, 'destroy'), $with($tenantAdminOnly, $module('expense_tracker')));
        $r->get('/v1/expenses/{id}/receipt', $lazy($expenses, 'serveReceipt'), $with($tenantAccess, $module('expense_tracker')));
        $r->post('/v1/expenses/{id}/receipt', $lazy($expenses, 'uploadReceipt'), $with($tenantAccess, $module('expense_tracker')));

        $dashboard = fn (): DashboardController => new DashboardController($this->pdo());
        $r->get('/v1/dashboard', $lazy($dashboard, 'show'), $tenantAccess);

        $reports = fn (): ReportController => new ReportController($this->pdo());
        $r->get('/v1/reports/ar-aging', $lazy($reports, 'arAging'), $with($tenantAccess, $module('financial_reports')));
        $r->get('/v1/reports/financials', $lazy($reports, 'financials'), $with($tenantAccess, $module('financial_reports')));

        $superAdmin = fn (): SuperAdminController => new SuperAdminController(
            $this->pdo(),
            new AuditLogger($this->pdo()),
            $this->basePath . '/storage',
            $version,
        );
        $plansCtl = fn (): PlanController => new PlanController($this->pdo(), new AuditLogger($this->pdo()));
        $superOnly = [$auth, $roles([Role::SUPER_ADMIN])];
        $r->get('/v1/public/plans', $lazy($plansCtl, 'publicIndex'));
        $r->get('/v1/super-admin/metrics', $lazy($superAdmin, 'metrics'), $superOnly);
        $r->get('/v1/super-admin/businesses', $lazy($superAdmin, 'businesses'), $superOnly);
        $r->get('/v1/super-admin/businesses/{id}', $lazy($superAdmin, 'showBusiness'), $superOnly);
        $r->patch('/v1/super-admin/businesses/{id}/status', $lazy($superAdmin, 'updateStatus'), $superOnly);
        $r->patch('/v1/super-admin/businesses/{id}/subscription', $lazy($superAdmin, 'updateSubscription'), $superOnly);
        $r->get('/v1/super-admin/audit-logs', $lazy($superAdmin, 'auditLogs'), $superOnly);
        $r->get('/v1/super-admin/system-health', $lazy($superAdmin, 'systemHealth'), $superOnly);
        $subBilling = fn (): SubscriptionBillingController => new SubscriptionBillingController($this->pdo(), new AuditLogger($this->pdo()));
        $r->get('/v1/super-admin/subscription-billing', $lazy($subBilling, 'overview'), $superOnly);
        $r->post('/v1/super-admin/subscription-invoices', $lazy($subBilling, 'createInvoice'), $superOnly);
        $r->post('/v1/super-admin/subscription-invoices/{id}/payments', $lazy($subBilling, 'postPayment'), $superOnly);
        $subReminders = fn (): SubscriptionReminderController => new SubscriptionReminderController(
            self::reminderService($this->pdo(), $this->basePath),
            new RateLimiter($this->pdo()),
        );
        $r->get('/v1/super-admin/subscription-reminders/due-soon', $lazy($subReminders, 'dueSoon'), $superOnly);
        $r->post('/v1/super-admin/subscription-reminders/send-due-soon', $lazy($subReminders, 'sendDueSoon'), $superOnly);
        $r->post('/v1/super-admin/subscription-invoices/{id}/reminders', $lazy($subReminders, 'sendOne'), $superOnly);
        $r->get('/v1/super-admin/plans', $lazy($plansCtl, 'index'), $superOnly);
        $r->patch('/v1/super-admin/plans/{plan}', $lazy($plansCtl, 'update'), $superOnly);

        return $this->router = $r;
    }

    /** Shared by the HTTP routes and bin/send-subscription-reminders.php so both use the same mail settings. */
    public static function reminderService(PDO $pdo, string $basePath): SubscriptionReminderService
    {
        return new SubscriptionReminderService($pdo, new AuditLogger($pdo), MailerFactory::fromEnv($basePath), [
            'support_email' => Env::get('BILLING_SUPPORT_EMAIL') ?: null,
            // .env values are single-line, so a literal "\n" in the setting marks a line break.
            'payment_instructions' => str_replace('\n', "\n", (string) Env::get('SUBSCRIPTION_PAYMENT_INSTRUCTIONS', '')) ?: null,
            'tenant_app_url' => Env::get('TENANT_APP_URL') ?: null,
            'tenant_site_url' => Env::get('TENANT_SITE_URL') ?: null,
        ]);
    }

    /** Structured error log line; request bodies and auth headers are never written (PII / secrets). */
    private function logException(Throwable $e, Request $request): void
    {
        $line = json_encode([
            'time' => date(DATE_ATOM),
            'level' => 'error',
            'request_id' => $request->requestId,
            'method' => $request->method,
            'path' => $request->path,
            'user_id' => ($request->attributes['auth'] ?? null)?->userId,
            'exception' => $e::class,
            'message' => $e->getMessage(),
            'at' => basename($e->getFile()) . ':' . $e->getLine(),
        ], JSON_UNESCAPED_SLASHES);
        @file_put_contents($this->basePath . '/storage/logs/app-' . date('Y-m-d') . '.log', $line . PHP_EOL, FILE_APPEND | LOCK_EX);
    }
}
