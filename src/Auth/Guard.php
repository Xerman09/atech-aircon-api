<?php
declare(strict_types=1);

namespace App\Auth;

use App\Http\HttpException;
use App\Http\Request;
use App\Support\PlanCatalog;
use PDO;

/**
 * Route middleware factories:
 *  - authenticate(): 401 unless a valid bearer token is present; stores AuthContext in $request->attributes['auth'].
 *  - roles([...]):   403 unless the principal has one of the roles.
 *  - tenant():       resolves $request->attributes['business_id'] — always the user's own business for tenant roles
 *                    (any client-supplied business_id is ignored); super_admin must name one via X-Business-Id.
 */
final class Guard
{
    public function __construct(private readonly TokenService $tokens, private readonly PDO $pdo)
    {
    }

    public function authenticate(): callable
    {
        return function (Request $request): void {
            $raw = $request->bearerToken();
            $ctx = $raw === null ? null : $this->tokens->resolve($raw);
            if ($ctx === null) {
                throw HttpException::unauthorized();
            }
            $request->attributes['auth'] = $ctx;
        };
    }

    /** @param list<string> $roles */
    public function roles(array $roles): callable
    {
        return static function (Request $request) use ($roles): void {
            $ctx = self::auth($request);
            if (!$ctx->hasRole($roles)) {
                throw HttpException::forbidden();
            }
        };
    }

    public function tenant(): callable
    {
        return function (Request $request): void {
            $ctx = self::auth($request);
            if (!$ctx->isSuperAdmin()) {
                $request->attributes['business_id'] = (int) $ctx->businessId;
                return;
            }
            $header = $request->header('x-business-id');
            if ($header === null || preg_match('/^[1-9]\d{0,18}$/', $header) !== 1) {
                throw HttpException::badRequest('Super admin requests to tenant endpoints must include an X-Business-Id header.');
            }
            $stmt = $this->pdo->prepare('SELECT id FROM businesses WHERE id = :id AND is_deleted = 0');
            $stmt->execute(['id' => (int) $header]);
            if ($stmt->fetchColumn() === false) {
                throw HttpException::notFound('Business not found.');
            }
            $request->attributes['business_id'] = (int) $header;
        };
    }

    /**
     * Plan entitlement check; must run after tenant(). Returns 403 `module_not_in_plan` when the business's
     * subscription plan has `$module` switched off. Super admins acting on a tenant are not restricted.
     */
    public function module(string $module): callable
    {
        PlanCatalog::assertKnownModule($module);
        return function (Request $request) use ($module): void {
            if (self::auth($request)->isSuperAdmin()) {
                return;
            }
            $modules = PlanCatalog::modulesForBusiness($this->pdo, self::businessId($request));
            if (($modules[$module] ?? false) !== true) {
                throw new HttpException(403, 'module_not_in_plan', 'This feature is not included in your current plan. Upgrade your plan to use it.', ['module' => $module]);
            }
        };
    }

    public static function auth(Request $request): AuthContext
    {
        $ctx = $request->attributes['auth'] ?? null;
        if (!$ctx instanceof AuthContext) {
            throw HttpException::unauthorized();
        }
        return $ctx;
    }

    public static function businessId(Request $request): int
    {
        $id = $request->attributes['business_id'] ?? null;
        if (!is_int($id)) {
            throw HttpException::forbidden('No tenant scope for this request.');
        }
        return $id;
    }
}
