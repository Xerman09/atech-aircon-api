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
use App\Controllers\RegistrationController;
use App\Controllers\ReportController;
use App\Controllers\ServiceLogController;
use App\Controllers\SubscriptionBillingController;
use App\Controllers\SuperAdminController;
use App\Registration\RegistrationService;
use App\Security\BotVerifier;
use App\Security\TurnstileVerifier;
use App\Http\Cors;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Http\Router;
use App\Security\RateLimiter;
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
    public function __construct(private readonly Closure $connect, private readonly string $basePath, private ?BotVerifier $bot = null)
    {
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
        $businessCtl = fn (): BusinessController => new BusinessController($this->pdo(), new AuditLogger($this->pdo()), $uploadRoot, $maxUploadBytes);

        $r->get('/v1/business', $lazy($businessCtl, 'current'), [$auth, $roles([Role::SUPER_ADMIN, Role::BUSINESS_ADMIN, Role::STAFF]), $tenant]);
        $r->patch('/v1/business/storefront', $lazy($businessCtl, 'updateStorefront'), [$auth, $roles([Role::SUPER_ADMIN, Role::BUSINESS_ADMIN]), $tenant]);
        $r->post('/v1/business/logo', $lazy($businessCtl, 'uploadLogo'), [$auth, $roles([Role::SUPER_ADMIN, Role::BUSINESS_ADMIN]), $tenant]);
        $r->get('/v1/public/uploads/{business_id}/{name}.{ext}', $lazy($businessCtl, 'serveUpload'));

        $tenantAccess = [$auth, $roles([Role::SUPER_ADMIN, Role::BUSINESS_ADMIN, Role::STAFF]), $tenant];
        $tenantAdminOnly = [$auth, $roles([Role::SUPER_ADMIN, Role::BUSINESS_ADMIN]), $tenant];

        $inquiries = fn (): InquiryController => new InquiryController($this->pdo(), new AuditLogger($this->pdo()));
        $r->get('/v1/inquiries', $lazy($inquiries, 'index'), $tenantAccess);
        $r->patch('/v1/inquiries/{id}/status', $lazy($inquiries, 'updateStatus'), $tenantAccess);
        $r->post('/v1/inquiries/{id}/convert', $lazy($inquiries, 'convert'), $tenantAccess);

        $customers = fn (): CustomerController => new CustomerController($this->pdo(), new AuditLogger($this->pdo()));
        $r->get('/v1/customers', $lazy($customers, 'index'), $tenantAccess);
        $r->get('/v1/customers/{id}', $lazy($customers, 'show'), $tenantAccess);
        $r->post('/v1/customers', $lazy($customers, 'store'), $tenantAccess);
        $r->patch('/v1/customers/{id}', $lazy($customers, 'update'), $tenantAccess);
        $r->delete('/v1/customers/{id}', $lazy($customers, 'destroy'), $tenantAdminOnly);

        $units = fn (): CustomerUnitController => new CustomerUnitController($this->pdo(), new AuditLogger($this->pdo()));
        $r->get('/v1/customers/{customer_id}/units', $lazy($units, 'index'), $tenantAccess);
        $r->post('/v1/customers/{customer_id}/units', $lazy($units, 'store'), $tenantAccess);
        $r->get('/v1/units/{id}', $lazy($units, 'show'), $tenantAccess);
        $r->patch('/v1/units/{id}', $lazy($units, 'update'), $tenantAccess);
        $r->delete('/v1/units/{id}', $lazy($units, 'destroy'), $tenantAdminOnly);

        $services = fn (): ServiceLogController => new ServiceLogController($this->pdo(), new AuditLogger($this->pdo()));
        $r->get('/v1/service-logs', $lazy($services, 'index'), $tenantAccess);
        $r->get('/v1/units/{unit_id}/service-logs', $lazy($services, 'unitLogs'), $tenantAccess);
        $r->post('/v1/units/{unit_id}/service-logs', $lazy($services, 'store'), $tenantAccess);
        $r->patch('/v1/service-logs/{id}', $lazy($services, 'update'), $tenantAccess);
        $r->delete('/v1/service-logs/{id}', $lazy($services, 'destroy'), $tenantAdminOnly);

        $invoices = fn (): InvoiceController => new InvoiceController($this->pdo(), new AuditLogger($this->pdo()));
        $r->get('/v1/invoices', $lazy($invoices, 'index'), $tenantAccess);
        $r->get('/v1/invoices/{id}', $lazy($invoices, 'show'), $tenantAccess);
        $r->post('/v1/invoices', $lazy($invoices, 'store'), $tenantAccess);
        $r->patch('/v1/invoices/{id}/status', $lazy($invoices, 'updateStatus'), $tenantAccess);

        $payments = fn (): PaymentController => new PaymentController($this->pdo(), new AuditLogger($this->pdo()));
        $r->get('/v1/payments', $lazy($payments, 'index'), $tenantAccess);
        $r->get('/v1/invoices/{invoice_id}/payments', $lazy($payments, 'invoicePayments'), $tenantAccess);
        $r->post('/v1/invoices/{invoice_id}/payments', $lazy($payments, 'store'), $tenantAccess);

        $expenses = fn (): ExpenseController => new ExpenseController($this->pdo(), new AuditLogger($this->pdo()), $uploadRoot, $maxUploadBytes);
        $r->get('/v1/expenses', $lazy($expenses, 'index'), $tenantAccess);
        $r->get('/v1/expenses/{id}', $lazy($expenses, 'show'), $tenantAccess);
        $r->post('/v1/expenses', $lazy($expenses, 'store'), $tenantAccess);
        $r->patch('/v1/expenses/{id}', $lazy($expenses, 'update'), $tenantAccess);
        $r->delete('/v1/expenses/{id}', $lazy($expenses, 'destroy'), $tenantAdminOnly);
        $r->get('/v1/expenses/{id}/receipt', $lazy($expenses, 'serveReceipt'), $tenantAccess);
        $r->post('/v1/expenses/{id}/receipt', $lazy($expenses, 'uploadReceipt'), $tenantAccess);

        $dashboard = fn (): DashboardController => new DashboardController($this->pdo());
        $r->get('/v1/dashboard', $lazy($dashboard, 'show'), $tenantAccess);

        $reports = fn (): ReportController => new ReportController($this->pdo());
        $r->get('/v1/reports/ar-aging', $lazy($reports, 'arAging'), $tenantAccess);
        $r->get('/v1/reports/financials', $lazy($reports, 'financials'), $tenantAccess);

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
        $r->get('/v1/super-admin/plans', $lazy($plansCtl, 'index'), $superOnly);
        $r->patch('/v1/super-admin/plans/{plan}', $lazy($plansCtl, 'update'), $superOnly);

        return $this->router = $r;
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
