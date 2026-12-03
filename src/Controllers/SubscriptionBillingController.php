<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Audit\AuditLogger;
use App\Auth\Guard;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Support\Input;
use App\Support\PlanCatalog;
use App\Support\Time;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;
use Throwable;

/**
 * Super Admin SaaS subscription billing, collected fee profit logs,
 * and unpaid/overdue client business tracking.
 */
final class SubscriptionBillingController
{
    public const MAX_PER_PAGE = 50;
    public const METHODS = ['cash', 'gcash', 'bank_transfer', 'card', 'other'];
    public const INVOICE_STATUSES = ['open', 'partially_paid', 'paid', 'overdue', 'void'];

    public function __construct(
        private readonly PDO $pdo,
        private readonly AuditLogger $audit,
    ) {
    }

    /** GET /v1/super-admin/subscription-billing?date_from=&date_to=&status=&q=&page=1&per_page=20 */
    public function overview(Request $request): Response
    {
        Guard::auth($request);

        $today = Time::now()->format('Y-m-d');
        $dateFrom = self::optionalDate($request->query['date_from'] ?? null, 'date_from');
        $dateTo = self::optionalDate($request->query['date_to'] ?? null, 'date_to');
        if ($dateFrom !== null && $dateTo !== null && $dateFrom > $dateTo) {
            throw HttpException::validation(['date_to' => 'End date must be on or after start date.']);
        }

        $status = self::enumFilter($request->query['status'] ?? null, self::INVOICE_STATUSES, 'status');
        $q = self::filter($request->query['q'] ?? null, 100);
        $page = self::positiveInt($request->query['page'] ?? '1', 'page', 10000);
        $perPage = self::positiveInt($request->query['per_page'] ?? '20', 'per_page', self::MAX_PER_PAGE);

        // 1. Collected Subscription Profit in selected date window
        $payWhere = ['sp.is_deleted = 0', 'b.is_deleted = 0'];
        $payParams = [];
        if ($dateFrom !== null) {
            $payWhere[] = 'sp.payment_date >= :p_from';
            $payParams['p_from'] = $dateFrom;
        }
        if ($dateTo !== null) {
            $payWhere[] = 'sp.payment_date <= :p_to';
            $payParams['p_to'] = $dateTo;
        }
        $payWhereSql = implode(' AND ', $payWhere);

        $paySumStmt = $this->pdo->prepare(
            "SELECT COALESCE(SUM(sp.amount), 0) AS collected_revenue, COUNT(*) AS payment_count
             FROM subscription_payments sp
             INNER JOIN businesses b ON b.id = sp.business_id
             WHERE {$payWhereSql}"
        );
        $paySumStmt->execute($payParams);
        $paySum = $paySumStmt->fetch() ?: [];

        // 2. Billed in selected window + Current Open/Overdue Receivables across all active invoices
        $invRangeWhere = ["si.is_deleted = 0", "si.status <> 'void'", "b.is_deleted = 0"];
        $invRangeParams = [];
        if ($dateFrom !== null) {
            $invRangeWhere[] = 'si.issue_date >= :i_from';
            $invRangeParams['i_from'] = $dateFrom;
        }
        if ($dateTo !== null) {
            $invRangeWhere[] = 'si.issue_date <= :i_to';
            $invRangeParams['i_to'] = $dateTo;
        }
        $invRangeStmt = $this->pdo->prepare(
            'SELECT COALESCE(SUM(si.amount_due), 0) AS billed_in_period
             FROM subscription_invoices si
             INNER JOIN businesses b ON b.id = si.business_id
             WHERE ' . implode(' AND ', $invRangeWhere)
        );
        $invRangeStmt->execute($invRangeParams);
        $billedInPeriod = (float) ($invRangeStmt->fetchColumn() ?: 0);

        $arStmt = $this->pdo->prepare(
            "SELECT
                COALESCE(SUM(si.balance_due), 0) AS total_unpaid_balance,
                COALESCE(SUM(CASE WHEN si.due_date < :today1 THEN si.balance_due ELSE 0 END), 0) AS overdue_balance,
                COUNT(DISTINCT CASE WHEN si.balance_due > 0 THEN si.business_id ELSE NULL END) AS unpaid_business_count,
                COUNT(CASE WHEN si.balance_due > 0 THEN 1 ELSE NULL END) AS open_invoice_count
             FROM subscription_invoices si
             INNER JOIN businesses b ON b.id = si.business_id
             WHERE si.is_deleted = 0 AND b.is_deleted = 0 AND si.status <> 'void' AND si.balance_due > 0"
        );
        $arStmt->execute(['today1' => $today]);
        $arRow = $arStmt->fetch() ?: [];

        $mrrVal = (float) ($this->pdo->query(
            "SELECT COALESCE(SUM(COALESCE(pd.monthly_price_php, 0)), 0)
             FROM businesses b
             LEFT JOIN plan_definitions pd ON pd.plan_key = b.subscription_plan AND pd.is_deleted = 0
             WHERE b.is_deleted = 0 AND b.status = 'active' AND b.subscription_status = 'active'"
        )->fetchColumn() ?: 0);

        // 3. Top Unpaid / Overdue Client Businesses Ranking
        $unpaidStmt = $this->pdo->prepare(
            "SELECT
                b.id AS business_id,
                b.name AS business_name,
                b.slug AS business_slug,
                b.status AS business_status,
                b.subscription_plan,
                b.subscription_status,
                b.phone,
                u_stats.owner_name,
                u_stats.owner_email,
                COUNT(*) AS open_invoice_count,
                SUM(CASE WHEN si.due_date < :today1 THEN 1 ELSE 0 END) AS overdue_invoice_count,
                COALESCE(SUM(si.amount_due), 0) AS total_billed,
                COALESCE(SUM(si.amount_paid), 0) AS total_paid,
                COALESCE(SUM(si.balance_due), 0) AS total_balance_due,
                COALESCE(SUM(CASE WHEN si.due_date < :today2 THEN si.balance_due ELSE 0 END), 0) AS overdue_balance,
                MIN(si.due_date) AS oldest_due_date,
                COALESCE(MAX(GREATEST(0, DATEDIFF(:today3, si.due_date))), 0) AS max_days_overdue
             FROM subscription_invoices si
             INNER JOIN businesses b ON b.id = si.business_id AND b.is_deleted = 0
             LEFT JOIN (
                SELECT business_id,
                       SUBSTRING_INDEX(GROUP_CONCAT(IF(role = 'business_admin', full_name, NULL) ORDER BY id ASC SEPARATOR '||'), '||', 1) AS owner_name,
                       SUBSTRING_INDEX(GROUP_CONCAT(IF(role = 'business_admin', email, NULL) ORDER BY id ASC SEPARATOR '||'), '||', 1) AS owner_email
                FROM users
                WHERE is_deleted = 0 AND business_id IS NOT NULL
                GROUP BY business_id
             ) u_stats ON u_stats.business_id = b.id
             WHERE si.is_deleted = 0 AND si.status <> 'void' AND si.balance_due > 0
             GROUP BY b.id, b.name, b.slug, b.status, b.subscription_plan, b.subscription_status, b.phone, u_stats.owner_name, u_stats.owner_email
             ORDER BY total_balance_due DESC, overdue_balance DESC, oldest_due_date ASC
             LIMIT 25"
        );
        $unpaidStmt->execute(['today1' => $today, 'today2' => $today, 'today3' => $today]);
        $unpaidCustomers = array_map(static fn (array $r): array => [
            'business_id' => (int) $r['business_id'],
            'business_name' => (string) $r['business_name'],
            'business_slug' => (string) $r['business_slug'],
            'business_status' => (string) $r['business_status'],
            'subscription_plan' => (string) $r['subscription_plan'],
            'subscription_status' => (string) $r['subscription_status'],
            'phone' => $r['phone'],
            'owner_name' => $r['owner_name'],
            'owner_email' => $r['owner_email'],
            'open_invoice_count' => (int) $r['open_invoice_count'],
            'overdue_invoice_count' => (int) $r['overdue_invoice_count'],
            'total_billed' => (float) $r['total_billed'],
            'total_paid' => (float) $r['total_paid'],
            'total_balance_due' => (float) $r['total_balance_due'],
            'overdue_balance' => (float) $r['overdue_balance'],
            'oldest_due_date' => $r['oldest_due_date'],
            'max_days_overdue' => (int) $r['max_days_overdue'],
        ], $unpaidStmt->fetchAll() ?: []);

        // 4. Monthly Profit & Revenue Logs
        $monthlyRows = $this->pdo->query(
            "SELECT
                DATE_FORMAT(sp.payment_date, '%Y-%m') AS month_key,
                COALESCE(SUM(sp.amount), 0) AS collected_profit,
                COUNT(*) AS payment_count,
                COUNT(DISTINCT sp.business_id) AS paying_businesses
             FROM subscription_payments sp
             INNER JOIN businesses b ON b.id = sp.business_id AND b.is_deleted = 0
             WHERE sp.is_deleted = 0
             GROUP BY DATE_FORMAT(sp.payment_date, '%Y-%m')
             ORDER BY month_key DESC
             LIMIT 12"
        )->fetchAll() ?: [];
        $monthlyLogs = array_map(static fn (array $r): array => [
            'month' => (string) $r['month_key'],
            'collected_profit' => (float) $r['collected_profit'],
            'payment_count' => (int) $r['payment_count'],
            'paying_businesses' => (int) $r['paying_businesses'],
        ], $monthlyRows);

        // 5. Filtered Invoices List
        $invWhere = ['si.is_deleted = 0', 'b.is_deleted = 0'];
        $invParams = [];
        if ($dateFrom !== null) {
            $invWhere[] = 'si.issue_date >= :li_from';
            $invParams['li_from'] = $dateFrom;
        }
        if ($dateTo !== null) {
            $invWhere[] = 'si.issue_date <= :li_to';
            $invParams['li_to'] = $dateTo;
        }
        if ($status !== null) {
            if ($status === 'overdue') {
                $invWhere[] = "((si.status <> 'paid' AND si.status <> 'void' AND si.due_date < :ov_today AND si.balance_due > 0) OR si.status = 'overdue')";
                $invParams['ov_today'] = $today;
            } else {
                $invWhere[] = 'si.status = :li_status';
                $invParams['li_status'] = $status;
            }
        }
        if ($q !== null) {
            $like = '%' . self::escapeLike($q) . '%';
            $invWhere[] = "(si.invoice_number LIKE :q1 ESCAPE '!' OR b.name LIKE :q2 ESCAPE '!' OR b.slug LIKE :q3 ESCAPE '!')";
            $invParams['q1'] = $like;
            $invParams['q2'] = $like;
            $invParams['q3'] = $like;
        }
        $invWhereSql = implode(' AND ', $invWhere);

        $invCountStmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM subscription_invoices si INNER JOIN businesses b ON b.id = si.business_id WHERE {$invWhereSql}"
        );
        $invCountStmt->execute($invParams);
        $invTotal = (int) $invCountStmt->fetchColumn();

        $invSql = "SELECT si.*, b.name AS business_name, b.slug AS business_slug,
                          GREATEST(0, DATEDIFF(:today_calc, si.due_date)) AS days_overdue
                   FROM subscription_invoices si
                   INNER JOIN businesses b ON b.id = si.business_id
                   WHERE {$invWhereSql}
                   ORDER BY (si.balance_due > 0) DESC, si.due_date ASC, si.id DESC
                   LIMIT :limit OFFSET :offset";
        $invStmt = $this->pdo->prepare($invSql);
        $invStmt->bindValue('today_calc', $today);
        foreach ($invParams as $k => $v) {
            $invStmt->bindValue($k, $v);
        }
        $invStmt->bindValue('limit', $perPage, PDO::PARAM_INT);
        $invStmt->bindValue('offset', ($page - 1) * $perPage, PDO::PARAM_INT);
        $invStmt->execute();
        $invoices = array_map(fn (array $r): array => self::formatInvoice($r, $today), $invStmt->fetchAll() ?: []);

        // 6. Recent Subscription Fee Payments Log
        $payLogStmt = $this->pdo->prepare(
            "SELECT sp.*, si.invoice_number, si.plan_key, b.name AS business_name, b.slug AS business_slug
             FROM subscription_payments sp
             INNER JOIN subscription_invoices si ON si.id = sp.subscription_invoice_id
             INNER JOIN businesses b ON b.id = sp.business_id
             WHERE {$payWhereSql}
             ORDER BY sp.payment_date DESC, sp.id DESC
             LIMIT 30"
        );
        $payLogStmt->execute($payParams);
        $payments = array_map([self::class, 'formatPayment'], $payLogStmt->fetchAll() ?: []);

        return Response::ok([
            'summary' => [
                'collected_revenue' => (float) ($paySum['collected_revenue'] ?? 0),
                'payment_count' => (int) ($paySum['payment_count'] ?? 0),
                'billed_in_period' => $billedInPeriod,
                'total_unpaid_balance' => (float) ($arRow['total_unpaid_balance'] ?? 0),
                'overdue_balance' => (float) ($arRow['overdue_balance'] ?? 0),
                'unpaid_business_count' => (int) ($arRow['unpaid_business_count'] ?? 0),
                'open_invoice_count' => (int) ($arRow['open_invoice_count'] ?? 0),
                'monthly_recurring_run_rate' => $mrrVal,
            ],
            'unpaid_customers' => $unpaidCustomers,
            'monthly_logs' => $monthlyLogs,
            'invoices' => $invoices,
            'payments' => $payments,
        ], [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $invTotal,
            'total_pages' => max(1, (int) ceil($invTotal / $perPage)),
            'as_of' => $today,
        ]);
    }

    /** POST /v1/super-admin/subscription-invoices */
    public function createInvoice(Request $request): Response
    {
        $ctx = Guard::auth($request);
        $body = $request->json();
        $in = new Input($body);

        $businessId = self::positiveInt((string) ($body['business_id'] ?? ''), 'business_id', 999_999_999);
        $planKey = $in->oneOf('plan_key', PlanCatalog::PLAN_KEYS);
        $periodStart = self::requiredDate($body['billing_period_start'] ?? null, 'billing_period_start');
        $periodEnd = self::requiredDate($body['billing_period_end'] ?? null, 'billing_period_end');
        $dueDate = self::requiredDate($body['due_date'] ?? null, 'due_date');
        $issueDate = self::optionalDate($body['issue_date'] ?? null, 'issue_date') ?? Time::now()->format('Y-m-d');
        $notes = $in->string('notes', false, 500);
        $in->validate();

        $rawAmount = $body['amount_due'] ?? null;
        if (!is_numeric($rawAmount) || (float) $rawAmount <= 0 || (float) $rawAmount > 9999999.99) {
            throw HttpException::validation(['amount_due' => 'Amount due must be greater than 0.00.']);
        }
        $amountDue = number_format((float) $rawAmount, 2, '.', '');

        if ($periodEnd < $periodStart) {
            throw HttpException::validation(['billing_period_end' => 'Period end must be on or after period start.']);
        }

        $bizStmt = $this->pdo->prepare('SELECT id, name, slug FROM businesses WHERE id = :id AND is_deleted = 0 LIMIT 1');
        $bizStmt->execute(['id' => $businessId]);
        $biz = $bizStmt->fetch();
        if ($biz === false) {
            throw HttpException::notFound('Business not found.');
        }

        $today = Time::now()->format('Y-m-d');
        $initialStatus = $dueDate < $today ? 'overdue' : 'open';

        try {
            $this->pdo->beginTransaction();

            $tmpNum = 'SUB-TMP-' . bin2hex(random_bytes(6));
            $ins = $this->pdo->prepare(
                'INSERT INTO subscription_invoices
                    (business_id, invoice_number, plan_key, billing_period_start, billing_period_end,
                     issue_date, due_date, amount_due, amount_paid, balance_due, status, notes, created_by)
                 VALUES
                    (:bid, :num, :pk, :ps, :pe, :iss, :due, :amt, 0.00, :bal, :st, :notes, :actor)'
            );
            $ins->execute([
                'bid' => $businessId,
                'num' => $tmpNum,
                'pk' => $planKey,
                'ps' => $periodStart,
                'pe' => $periodEnd,
                'iss' => $issueDate,
                'due' => $dueDate,
                'amt' => $amountDue,
                'bal' => $amountDue,
                'st' => $initialStatus,
                'notes' => $notes,
                'actor' => $ctx->userId,
            ]);
            $id = (int) $this->pdo->lastInsertId();
            $invNum = sprintf('SUB-%05d', $id);
            $this->pdo->prepare('UPDATE subscription_invoices SET invoice_number = :n WHERE id = :id')
                ->execute(['n' => $invNum, 'id' => $id]);

            $this->audit->log('super_admin.subscription_invoice.created', [
                'business_id' => $businessId,
                'user_id' => $ctx->userId,
                'entity_type' => 'subscription_invoice',
                'entity_id' => $id,
                'new' => ['invoice_number' => $invNum, 'plan_key' => $planKey, 'amount_due' => $amountDue, 'due_date' => $dueDate],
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

        $rowStmt = $this->pdo->prepare(
            'SELECT si.*, b.name AS business_name, b.slug AS business_slug,
                    GREATEST(0, DATEDIFF(:today, si.due_date)) AS days_overdue
             FROM subscription_invoices si
             INNER JOIN businesses b ON b.id = si.business_id
             WHERE si.id = :id LIMIT 1'
        );
        $rowStmt->execute(['today' => $today, 'id' => $id]);

        return Response::ok(self::formatInvoice($rowStmt->fetch() ?: [], $today), null, 201);
    }

    /** POST /v1/super-admin/subscription-invoices/{id}/payments */
    public function postPayment(Request $request): Response
    {
        $ctx = Guard::auth($request);
        $invoiceId = self::positiveInt((string) ($request->params['id'] ?? ''), 'id', 999_999_999);
        $body = $request->json();
        $in = new Input($body);

        $paymentDate = self::requiredDate($body['payment_date'] ?? null, 'payment_date');
        $method = $in->oneOf('method', self::METHODS, 'gcash');
        $ref = $in->string('reference_number', false, 100);
        $orNum = $in->string('or_number', false, 60);
        $notes = $in->string('notes', false, 500);
        $in->validate();

        $rawAmount = $body['amount'] ?? null;
        if (!is_numeric($rawAmount) || (float) $rawAmount <= 0 || (float) $rawAmount > 9999999.99) {
            throw HttpException::validation(['amount' => 'Payment amount must be greater than 0.00.']);
        }
        $amount = round((float) $rawAmount, 2);

        $idempotencyKey = trim((string) ($request->header('idempotency-key') ?? ($body['idempotency_key'] ?? '')));
        if ($idempotencyKey === '' || mb_strlen($idempotencyKey) > 100) {
            throw HttpException::validation(['idempotency_key' => 'Idempotency key is required (max 100 characters).']);
        }

        $today = Time::now()->format('Y-m-d');

        // A retried request (same Idempotency-Key) gets the original result back instead of an error.
        $replay = $this->replayPayment($idempotencyKey, $invoiceId, $today);
        if ($replay !== null) {
            return $replay;
        }

        try {
            $this->pdo->beginTransaction();

            $invStmt = $this->pdo->prepare('SELECT * FROM subscription_invoices WHERE id = :id AND is_deleted = 0 LIMIT 1 FOR UPDATE');
            $invStmt->execute(['id' => $invoiceId]);
            $inv = $invStmt->fetch();
            if ($inv === false) {
                throw HttpException::notFound('Subscription invoice not found.');
            }

            // Re-check under the invoice lock: a concurrent request with the same key may have just committed.
            // This is the first consistent read in the transaction, so it sees that commit.
            $dupStmt = $this->pdo->prepare('SELECT id FROM subscription_payments WHERE idempotency_key = :ik LIMIT 1');
            $dupStmt->execute(['ik' => $idempotencyKey]);
            if ($dupStmt->fetchColumn() !== false) {
                $this->pdo->rollBack();
                return $this->replayPayment($idempotencyKey, $invoiceId, $today)
                    ?? throw new HttpException(409, 'idempotency_key_conflict', 'This Idempotency-Key was already used.');
            }
            if ($inv['status'] === 'void') {
                throw HttpException::validation(['_form' => 'Cannot record payment on a voided subscription invoice.']);
            }
            $currentBalance = round((float) $inv['balance_due'], 2);
            if ($currentBalance <= 0.0) {
                throw HttpException::validation(['_form' => 'This subscription invoice is already fully paid.']);
            }
            if ($amount > $currentBalance + 0.0001) {
                throw HttpException::validation(['amount' => 'Payment exceeds remaining balance of PHP ' . number_format($currentBalance, 2) . '.']);
            }

            $newPaid = round((float) $inv['amount_paid'] + $amount, 2);
            $newBalance = max(0.0, round((float) $inv['amount_due'] - $newPaid, 2));
            $nextInvStatus = $newBalance <= 0.0 ? 'paid' : 'partially_paid';

            $payIns = $this->pdo->prepare(
                'INSERT INTO subscription_payments
                    (subscription_invoice_id, business_id, payment_date, amount, method, reference_number, or_number, idempotency_key, notes, created_by)
                 VALUES
                    (:iid, :bid, :pd, :amt, :m, :ref, :or, :ik, :notes, :actor)'
            );
            $payIns->execute([
                'iid' => $invoiceId,
                'bid' => (int) $inv['business_id'],
                'pd' => $paymentDate,
                'amt' => number_format($amount, 2, '.', ''),
                'm' => $method,
                'ref' => $ref,
                'or' => $orNum,
                'ik' => $idempotencyKey,
                'notes' => $notes,
                'actor' => $ctx->userId,
            ]);
            $payId = (int) $this->pdo->lastInsertId();

            $this->pdo->prepare(
                'UPDATE subscription_invoices
                 SET amount_paid = :paid, balance_due = :bal, status = :st, updated_by = :actor
                 WHERE id = :id'
            )->execute([
                'paid' => number_format($newPaid, 2, '.', ''),
                'bal' => number_format($newBalance, 2, '.', ''),
                'st' => $nextInvStatus,
                'actor' => $ctx->userId,
                'id' => $invoiceId,
            ]);

            if ($nextInvStatus === 'paid') {
                $this->pdo->prepare(
                    "UPDATE businesses
                     SET subscription_plan = :pk,
                         subscription_status = 'active',
                         subscription_expires_at = GREATEST(COALESCE(subscription_expires_at, '1970-01-01 00:00:00'), :exp),
                         updated_by = :actor
                     WHERE id = :bid AND is_deleted = 0"
                )->execute([
                    'pk' => $inv['plan_key'],
                    'exp' => $inv['billing_period_end'] . ' 23:59:59',
                    'actor' => $ctx->userId,
                    'bid' => (int) $inv['business_id'],
                ]);
            }

            $this->audit->log('super_admin.subscription_payment.posted', [
                'business_id' => (int) $inv['business_id'],
                'user_id' => $ctx->userId,
                'entity_type' => 'subscription_payment',
                'entity_id' => $payId,
                'new' => ['invoice_number' => $inv['invoice_number'], 'amount' => $amount, 'method' => $method, 'new_balance' => $newBalance],
                'ip' => $request->ip,
                'user_agent' => $request->userAgent(),
                'request_id' => $request->requestId,
            ]);

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            // Same key committed by a concurrent request on another invoice row: unique index uk_sub_payments_idempotency.
            if ($e instanceof PDOException && $e->getCode() === '23000' && str_contains($e->getMessage(), 'uk_sub_payments_idempotency')) {
                $replay = $this->replayPayment($idempotencyKey, $invoiceId, $today);
                if ($replay !== null) {
                    return $replay;
                }
            }
            throw $e;
        }

        $payStmt = $this->pdo->prepare(
            'SELECT sp.*, si.invoice_number, si.plan_key, b.name AS business_name, b.slug AS business_slug
             FROM subscription_payments sp
             INNER JOIN subscription_invoices si ON si.id = sp.subscription_invoice_id
             INNER JOIN businesses b ON b.id = sp.business_id
             WHERE sp.id = :id LIMIT 1'
        );
        $payStmt->execute(['id' => $payId]);

        return Response::ok([
            'payment' => self::formatPayment($payStmt->fetch() ?: []),
            'invoice_status' => $nextInvStatus,
            'balance_due' => $newBalance,
            'as_of' => $today,
        ], null, 201);
    }

    /**
     * Idempotent replay: if a payment with this key exists, return it (200, meta.idempotent_replay = true).
     * A key already used for a different invoice is a client error (409).
     */
    private function replayPayment(string $idempotencyKey, int $invoiceId, string $today): ?Response
    {
        $stmt = $this->pdo->prepare(
            'SELECT sp.*, si.invoice_number, si.plan_key, si.status AS invoice_status, si.balance_due AS invoice_balance_due,
                    b.name AS business_name, b.slug AS business_slug
             FROM subscription_payments sp
             INNER JOIN subscription_invoices si ON si.id = sp.subscription_invoice_id
             INNER JOIN businesses b ON b.id = sp.business_id
             WHERE sp.idempotency_key = :ik LIMIT 1'
        );
        $stmt->execute(['ik' => $idempotencyKey]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        if ((int) $row['subscription_invoice_id'] !== $invoiceId) {
            throw new HttpException(409, 'idempotency_key_conflict', 'This Idempotency-Key was already used for a different subscription invoice.');
        }
        return Response::ok([
            'payment' => self::formatPayment($row),
            'invoice_status' => (string) $row['invoice_status'],
            'balance_due' => (float) $row['invoice_balance_due'],
            'as_of' => $today,
        ], ['idempotent_replay' => true], 200);
    }

    /** @param array<string, mixed> $r @return array<string, mixed> */
    private static function formatInvoice(array $r, string $today): array
    {
        $bal = (float) ($r['balance_due'] ?? 0);
        $rawStatus = (string) ($r['status'] ?? 'open');
        $effectiveStatus = ($bal > 0 && $rawStatus !== 'void' && (string) $r['due_date'] < $today && $rawStatus === 'open')
            ? 'overdue'
            : $rawStatus;

        return [
            'id' => (int) $r['id'],
            'business_id' => (int) $r['business_id'],
            'business_name' => (string) ($r['business_name'] ?? ''),
            'business_slug' => (string) ($r['business_slug'] ?? ''),
            'invoice_number' => (string) $r['invoice_number'],
            'plan_key' => (string) $r['plan_key'],
            'billing_period_start' => (string) $r['billing_period_start'],
            'billing_period_end' => (string) $r['billing_period_end'],
            'issue_date' => (string) $r['issue_date'],
            'due_date' => (string) $r['due_date'],
            'amount_due' => (float) $r['amount_due'],
            'amount_paid' => (float) $r['amount_paid'],
            'balance_due' => $bal,
            'status' => $effectiveStatus,
            'days_overdue' => $bal > 0 ? (int) ($r['days_overdue'] ?? 0) : 0,
            'notes' => $r['notes'] ?? null,
            'created_at' => Time::iso($r['created_at'] ?? null),
        ];
    }

    /** @param array<string, mixed> $r @return array<string, mixed> */
    private static function formatPayment(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'subscription_invoice_id' => (int) $r['subscription_invoice_id'],
            'invoice_number' => (string) ($r['invoice_number'] ?? ''),
            'plan_key' => (string) ($r['plan_key'] ?? ''),
            'business_id' => (int) $r['business_id'],
            'business_name' => (string) ($r['business_name'] ?? ''),
            'business_slug' => (string) ($r['business_slug'] ?? ''),
            'payment_date' => (string) $r['payment_date'],
            'amount' => (float) $r['amount'],
            'method' => (string) $r['method'],
            'reference_number' => $r['reference_number'] ?? null,
            'or_number' => $r['or_number'] ?? null,
            'notes' => $r['notes'] ?? null,
            'created_at' => Time::iso($r['created_at'] ?? null),
        ];
    }

    private static function requiredDate(mixed $value, string $field): string
    {
        $parsed = self::optionalDate($value, $field);
        if ($parsed === null) {
            throw HttpException::validation([$field => 'Enter a valid date (YYYY-MM-DD).']);
        }
        return $parsed;
    }

    private static function optionalDate(mixed $value, string $field): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        $v = trim($value);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) !== 1) {
            throw HttpException::validation([$field => 'Date must match YYYY-MM-DD.']);
        }
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $v, new DateTimeZone('Asia/Manila'));
        if ($dt === false || $dt->format('Y-m-d') !== $v) {
            throw HttpException::validation([$field => 'Invalid calendar date.']);
        }
        return $v;
    }

    private static function filter(mixed $value, int $max): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        $v = trim($value);
        if (mb_strlen($v) > $max) {
            throw HttpException::validation(['q' => "Search query must be at most {$max} characters."]);
        }
        return $v;
    }

    /** @param list<string> $allowed */
    private static function enumFilter(mixed $value, array $allowed, string $field): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        $v = trim($value);
        if (!in_array($v, $allowed, true)) {
            throw HttpException::validation([$field => 'Choose one of: ' . implode(', ', $allowed) . '.']);
        }
        return $v;
    }

    private static function positiveInt(mixed $value, string $field, int $max): int
    {
        if (!is_string($value) || preg_match('/^[1-9]\d{0,8}$/', $value) !== 1 || (int) $value > $max) {
            throw HttpException::validation([$field => "Must be a whole number between 1 and {$max}."]);
        }
        return (int) $value;
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }
}
