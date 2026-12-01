<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Audit\AuditLogger;
use App\Auth\Guard;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Support\PlanCatalog;
use PDO;
use Throwable;

/**
 * Manages configurable SaaS subscription tiers and module entitlements.
 */
final class PlanController
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly AuditLogger $audit,
    ) {
    }

    /** GET /v1/public/plans */
    public function publicIndex(): Response
    {
        $rows = $this->pdo->query(
            "SELECT * FROM plan_definitions WHERE is_deleted = 0 AND is_active = 1 ORDER BY sort_order ASC, id ASC"
        )->fetchAll();

        $plans = array_map(
            static fn (array $row): array => PlanCatalog::formatRow($row, 0),
            $rows ?: [],
        );

        return Response::ok([
            'plans' => $plans,
            'module_catalog' => PlanCatalog::moduleDefinitions(),
        ]);
    }

    /** GET /v1/super-admin/plans */
    public function index(Request $request): Response
    {
        Guard::auth($request);

        $rows = $this->pdo->query(
            "SELECT * FROM plan_definitions WHERE is_deleted = 0 ORDER BY sort_order ASC, id ASC"
        )->fetchAll();

        $countsStmt = $this->pdo->query(
            "SELECT subscription_plan, COUNT(*) AS cnt FROM businesses WHERE is_deleted = 0 GROUP BY subscription_plan"
        );
        $counts = [];
        foreach ($countsStmt ?: [] as $cntRow) {
            $counts[(string) $cntRow['subscription_plan']] = (int) $cntRow['cnt'];
        }

        $plans = array_map(
            static fn (array $row): array => PlanCatalog::formatRow(
                $row,
                $counts[(string) $row['plan_key']] ?? 0,
            ),
            $rows ?: [],
        );

        return Response::ok([
            'plans' => $plans,
            'module_catalog' => PlanCatalog::moduleDefinitions(),
        ]);
    }

    /** PATCH /v1/super-admin/plans/{plan} */
    public function update(Request $request): Response
    {
        $auth = Guard::auth($request);
        $planKey = strtolower((string) ($request->params['plan'] ?? ''));
        if (!in_array($planKey, PlanCatalog::PLAN_KEYS, true)) {
            throw HttpException::notFound('Subscription plan not found.');
        }

        $row = $this->findPlanOrFail($planKey);
        $decoded = json_decode((string) ($row['modules_json'] ?? '{}'), true);
        $existingModules = PlanCatalog::normalizeModules(is_array($decoded) ? $decoded : []);

        $validated = PlanCatalog::validateUpdate($request->json(), $existingModules);
        if ($validated === []) {
            throw HttpException::validation(['_form' => 'Provide at least one plan setting or module toggle to update.']);
        }

        $sets = ['updated_by = :actor', 'updated_at = NOW()'];
        $params = ['actor' => $auth->userId, 'plan_key' => $planKey];

        foreach (['name', 'tagline', 'monthly_price_php', 'max_users', 'allow_custom_branding', 'allow_subdomain'] as $col) {
            if (array_key_exists($col, $validated)) {
                $sets[] = "{$col} = :{$col}";
                $params[$col] = $validated[$col];
            }
        }
        if (array_key_exists('modules', $validated)) {
            $sets[] = 'modules_json = :modules_json';
            $params['modules_json'] = (string) json_encode($validated['modules'], JSON_UNESCAPED_SLASHES);
        }

        try {
            $this->pdo->beginTransaction();

            $this->pdo->prepare(
                sprintf('UPDATE plan_definitions SET %s WHERE plan_key = :plan_key AND is_deleted = 0', implode(', ', $sets))
            )->execute($params);

            $this->audit->log('super_admin.plan.updated', [
                'user_id' => $auth->userId,
                'entity_type' => 'plan_definition',
                'entity_id' => (int) $row['id'],
                'old' => PlanCatalog::formatRow($row),
                'new' => $validated,
                'ip' => $request->ip,
                'user_agent' => $request->userAgent(),
                'request_id' => $request->requestId,
            ]);

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $fresh = $this->findPlanOrFail($planKey);
        $cntStmt = $this->pdo->prepare('SELECT COUNT(*) FROM businesses WHERE is_deleted = 0 AND subscription_plan = :pk');
        $cntStmt->execute(['pk' => $planKey]);

        return Response::ok(PlanCatalog::formatRow($fresh, (int) $cntStmt->fetchColumn()));
    }

    /** @return array<string, mixed> */
    private function findPlanOrFail(string $planKey): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM plan_definitions WHERE plan_key = :pk AND is_deleted = 0 LIMIT 1');
        $stmt->execute(['pk' => $planKey]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw HttpException::notFound('Subscription plan not found.');
        }
        return $row;
    }
}
