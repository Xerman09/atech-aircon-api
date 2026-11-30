<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Auth\Guard;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Financial Reports controller.
 * Phase 16: Accounts Receivable Aging Report (`GET /v1/reports/ar-aging`).
 * Phase 17: Sales (Unit Sales vs. Servicing), Expense (by category), and Net Income P&L (`GET /v1/reports/financials`).
 */
final class ReportController
{
    public const AGING_BRACKETS = ['current', '1_30', '31_60', '60_plus'];
    public const ACCOUNTING_BASES = ['accrual', 'cash'];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** GET /v1/reports/ar-aging?as_of=YYYY-MM-DD&bracket=current|1_30|31_60|60_plus&q= */
    public function arAging(Request $request): Response
    {
        $businessId = Guard::businessId($request);
        $tz = new DateTimeZone('Asia/Manila');
        $today = (new DateTimeImmutable('now', $tz))->format('Y-m-d');

        $asOf = self::queryDate($request->query['as_of'] ?? null, 'as_of') ?? $today;
        $bracketFilter = self::enumFilter($request->query['bracket'] ?? null, self::AGING_BRACKETS, 'bracket');
        $q = self::filter($request->query['q'] ?? null, 100);

        $where = [
            'i.business_id = :business_id',
            'i.is_deleted = 0',
            'c.is_deleted = 0',
            "i.status IN ('issued', 'partially_paid', 'paid')",
            'i.issue_date <= :as_of_issue',
        ];
        $params = [
            'business_id' => $businessId,
            'as_of_issue' => $asOf,
            'as_of_pay' => $asOf,
            'as_of_diff' => $asOf,
        ];

        if ($q !== null) {
            $like = '%' . self::escapeLike($q) . '%';
            $where[] = "(i.invoice_number LIKE :q1 ESCAPE '!' OR c.full_name LIKE :q2 ESCAPE '!' OR c.customer_code LIKE :q3 ESCAPE '!')";
            $params['q1'] = $like;
            $params['q2'] = $like;
            $params['q3'] = $like;
        }

        $whereSql = implode(' AND ', $where);

        $stmt = $this->pdo->prepare(
            "SELECT i.id, i.invoice_number, i.document_type, i.status, i.issue_date, i.due_date,
                    i.currency, i.total_amount,
                    c.id AS customer_id, c.full_name AS customer_name, c.customer_code, c.phone AS customer_phone,
                    COALESCE((
                        SELECT SUM(p.amount)
                        FROM payments p
                        WHERE p.business_id = i.business_id
                          AND p.invoice_id = i.id
                          AND p.is_deleted = 0
                          AND p.status = 'posted'
                          AND p.payment_date <= :as_of_pay
                    ), 0) AS paid_as_of,
                    DATEDIFF(:as_of_diff, COALESCE(i.due_date, i.issue_date)) AS raw_days_overdue
             FROM invoices i
             INNER JOIN customers c ON c.business_id = i.business_id AND c.id = i.customer_id
             WHERE {$whereSql}
             ORDER BY raw_days_overdue DESC, i.issue_date ASC, i.id ASC"
        );
        $stmt->execute($params);

        $brackets = [
            'current' => ['amount' => 0.0, 'count' => 0],
            'days_1_30' => ['amount' => 0.0, 'count' => 0],
            'days_31_60' => ['amount' => 0.0, 'count' => 0],
            'days_60_plus' => ['amount' => 0.0, 'count' => 0],
            'total_ar' => ['amount' => 0.0, 'count' => 0],
        ];

        $items = [];
        foreach ($stmt->fetchAll() as $row) {
            $totalAmount = round((float) $row['total_amount'], 2);
            $paidAsOf = round((float) $row['paid_as_of'], 2);
            $balanceAsOf = max(0.0, round($totalAmount - $paidAsOf, 2));
            if ($balanceAsOf <= 0.00) {
                continue;
            }

            $daysOverdue = max(0, (int) $row['raw_days_overdue']);
            if ($daysOverdue === 0) {
                $bracket = 'current';
                $bKey = 'current';
            } elseif ($daysOverdue <= 30) {
                $bracket = '1_30';
                $bKey = 'days_1_30';
            } elseif ($daysOverdue <= 60) {
                $bracket = '31_60';
                $bKey = 'days_31_60';
            } else {
                $bracket = '60_plus';
                $bKey = 'days_60_plus';
            }

            $brackets[$bKey]['amount'] = round($brackets[$bKey]['amount'] + $balanceAsOf, 2);
            $brackets[$bKey]['count']++;
            $brackets['total_ar']['amount'] = round($brackets['total_ar']['amount'] + $balanceAsOf, 2);
            $brackets['total_ar']['count']++;

            if ($bracketFilter !== null && $bracket !== $bracketFilter) {
                continue;
            }

            $items[] = [
                'id' => (int) $row['id'],
                'invoice_number' => $row['invoice_number'],
                'document_type' => $row['document_type'],
                'status' => $row['status'],
                'issue_date' => $row['issue_date'],
                'due_date' => $row['due_date'],
                'currency' => $row['currency'],
                'customer_id' => (int) $row['customer_id'],
                'customer_name' => $row['customer_name'],
                'customer_code' => $row['customer_code'],
                'customer_phone' => $row['customer_phone'],
                'total_amount' => $totalAmount,
                'amount_paid_as_of' => $paidAsOf,
                'balance_due_as_of' => $balanceAsOf,
                'days_overdue' => $daysOverdue,
                'bracket' => $bracket,
            ];
        }

        return Response::ok([
            'as_of' => $asOf,
            'brackets' => $brackets,
            'items' => $items,
        ]);
    }

    /** GET /v1/reports/financials?date_from=YYYY-MM-DD&date_to=YYYY-MM-DD&basis=accrual|cash */
    public function financials(Request $request): Response
    {
        $businessId = Guard::businessId($request);
        $tz = new DateTimeZone('Asia/Manila');
        $now = new DateTimeImmutable('now', $tz);
        $defaultFrom = $now->format('Y-m-01');
        $defaultTo = $now->format('Y-m-d');

        $dateFrom = self::queryDate($request->query['date_from'] ?? null, 'date_from') ?? $defaultFrom;
        $dateTo = self::queryDate($request->query['date_to'] ?? null, 'date_to') ?? $defaultTo;
        if ($dateTo < $dateFrom) {
            throw HttpException::validation(['date_to' => 'End date cannot be earlier than start date.']);
        }
        $basis = self::enumFilter($request->query['basis'] ?? null, self::ACCOUNTING_BASES, 'basis') ?? 'accrual';

        // 1. Accrual Sales (issued/partially_paid/paid invoices in date range)
        $accrualInvStmt = $this->pdo->prepare(
            "SELECT COUNT(*) AS invoice_count,
                    COALESCE(SUM(total_amount), 0) AS total_billed,
                    COALESCE(SUM(tax_total), 0) AS tax_total
             FROM invoices
             WHERE business_id = :b AND is_deleted = 0
               AND status IN ('issued', 'partially_paid', 'paid')
               AND issue_date BETWEEN :from AND :to"
        );
        $accrualInvStmt->execute(['b' => $businessId, 'from' => $dateFrom, 'to' => $dateTo]);
        $accrualInv = $accrualInvStmt->fetch() ?: [];
        $accrualBilledTotal = round((float) ($accrualInv['total_billed'] ?? 0), 2);
        $accrualInvoiceCount = (int) ($accrualInv['invoice_count'] ?? 0);

        $accrualItemsStmt = $this->pdo->prepare(
            "SELECT ii.item_type, COALESCE(SUM(ii.line_total), 0) AS amount
             FROM invoice_items ii
             INNER JOIN invoices i ON i.business_id = ii.business_id AND i.id = ii.invoice_id
             WHERE ii.business_id = :b AND ii.is_deleted = 0 AND i.is_deleted = 0
               AND i.status IN ('issued', 'partially_paid', 'paid')
               AND i.issue_date BETWEEN :from AND :to
             GROUP BY ii.item_type"
        );
        $accrualItemsStmt->execute(['b' => $businessId, 'from' => $dateFrom, 'to' => $dateTo]);
        $accrualMix = ['unit_sale' => 0.0, 'service' => 0.0, 'parts' => 0.0, 'other' => 0.0];
        foreach ($accrualItemsStmt->fetchAll() as $row) {
            $type = (string) $row['item_type'];
            if (array_key_exists($type, $accrualMix)) {
                $accrualMix[$type] = round((float) $row['amount'], 2);
            }
        }

        // 2. Cash Collections (posted payments in date range) + proportional item_type mix
        $cashPayStmt = $this->pdo->prepare(
            "SELECT p.invoice_id, SUM(p.amount) AS collected, COUNT(*) AS pay_count
             FROM payments p
             INNER JOIN invoices i ON i.business_id = p.business_id AND i.id = p.invoice_id
             WHERE p.business_id = :b AND p.is_deleted = 0 AND i.is_deleted = 0
               AND p.status = 'posted'
               AND p.payment_date BETWEEN :from AND :to
             GROUP BY p.invoice_id"
        );
        $cashPayStmt->execute(['b' => $businessId, 'from' => $dateFrom, 'to' => $dateTo]);
        $cashRows = $cashPayStmt->fetchAll();

        $cashCollectedTotal = 0.0;
        $cashPaymentCount = 0;
        $cashMix = ['unit_sale' => 0.0, 'service' => 0.0, 'parts' => 0.0, 'other' => 0.0];

        if ($cashRows !== []) {
            $invIds = array_map(static fn (array $r): int => (int) $r['invoice_id'], $cashRows);
            $placeholders = implode(',', array_fill(0, count($invIds), '?'));
            $mixStmt = $this->pdo->prepare(
                "SELECT invoice_id, item_type, COALESCE(SUM(line_total), 0) AS amount
                 FROM invoice_items
                 WHERE business_id = ? AND is_deleted = 0 AND invoice_id IN ({$placeholders})
                 GROUP BY invoice_id, item_type"
            );
            $mixStmt->execute(array_merge([$businessId], $invIds));
            $perInvMix = [];
            foreach ($mixStmt->fetchAll() as $m) {
                $iid = (int) $m['invoice_id'];
                $perInvMix[$iid][(string) $m['item_type']] = (float) $m['amount'];
            }

            foreach ($cashRows as $cr) {
                $iid = (int) $cr['invoice_id'];
                $collected = round((float) $cr['collected'], 2);
                $cashCollectedTotal = round($cashCollectedTotal + $collected, 2);
                $cashPaymentCount += (int) $cr['pay_count'];

                $invMix = $perInvMix[$iid] ?? [];
                $invSum = array_sum($invMix);
                if ($invSum > 0) {
                    foreach ($invMix as $t => $amt) {
                        if (array_key_exists($t, $cashMix)) {
                            $cashMix[$t] = round($cashMix[$t] + ($collected * ($amt / $invSum)), 2);
                        }
                    }
                } else {
                    $cashMix['other'] = round($cashMix['other'] + $collected, 2);
                }
            }
        }

        $grossSales = $basis === 'cash' ? $cashCollectedTotal : $accrualBilledTotal;
        $salesMix = $basis === 'cash' ? $cashMix : $accrualMix;
        $salesRecordCount = $basis === 'cash' ? $cashPaymentCount : $accrualInvoiceCount;

        // 3. Expenses by Category in date range
        $expStmt = $this->pdo->prepare(
            'SELECT category, COUNT(*) AS cnt, COALESCE(SUM(amount), 0) AS amount
             FROM expenses
             WHERE business_id = :b AND is_deleted = 0 AND expense_date BETWEEN :from AND :to
             GROUP BY category'
        );
        $expStmt->execute(['b' => $businessId, 'from' => $dateFrom, 'to' => $dateTo]);
        $expenseByCat = [
            'cogs_parts' => ['amount' => 0.0, 'count' => 0],
            'fuel_field_ops' => ['amount' => 0.0, 'count' => 0],
            'overhead' => ['amount' => 0.0, 'count' => 0],
        ];
        $totalExpenses = 0.0;
        $expenseCount = 0;
        foreach ($expStmt->fetchAll() as $er) {
            $cat = (string) $er['category'];
            $amt = round((float) $er['amount'], 2);
            $cnt = (int) $er['cnt'];
            if (array_key_exists($cat, $expenseByCat)) {
                $expenseByCat[$cat] = ['amount' => $amt, 'count' => $cnt];
            }
            $totalExpenses = round($totalExpenses + $amt, 2);
            $expenseCount += $cnt;
        }

        // 4. Profit & Loss (Net Income)
        $netIncome = round($grossSales - $totalExpenses, 2);
        $profitMarginPct = $grossSales > 0 ? round(($netIncome / $grossSales) * 100, 1) : 0.0;

        return Response::ok([
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'basis' => $basis,
            'comparison' => [
                'accrual_billed_total' => $accrualBilledTotal,
                'cash_collected_total' => $cashCollectedTotal,
            ],
            'sales' => [
                'gross_sales' => $grossSales,
                'record_count' => $salesRecordCount,
                'unit_sales' => $salesMix['unit_sale'],
                'servicing' => $salesMix['service'],
                'parts' => $salesMix['parts'],
                'other' => $salesMix['other'],
            ],
            'expenses' => [
                'total_expenses' => $totalExpenses,
                'expense_count' => $expenseCount,
                'by_category' => $expenseByCat,
            ],
            'pnl' => [
                'gross_sales' => $grossSales,
                'total_expenses' => $totalExpenses,
                'net_income' => $netIncome,
                'profit_margin_pct' => $profitMarginPct,
            ],
        ]);
    }

    private static function queryDate(mixed $raw, string $field): ?string
    {
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }
        $trimmed = trim($raw);
        $tz = new DateTimeZone('Asia/Manila');
        $parsed = preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) === 1
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed, $tz)
            : false;
        if ($parsed === false || $parsed->format('Y-m-d') !== $trimmed) {
            throw HttpException::validation([$field => 'Enter a valid date in YYYY-MM-DD format.']);
        }
        return $trimmed;
    }

    private static function filter(mixed $value, int $max): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (mb_strlen($value) > $max) {
            throw HttpException::validation(['q' => "Search query must be at most {$max} characters."]);
        }
        return $value;
    }

    /** @param list<string> $allowed */
    private static function enumFilter(mixed $value, array $allowed, string $field): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        $value = trim($value);
        if (!in_array($value, $allowed, true)) {
            throw HttpException::validation([$field => 'Choose one of: ' . implode(', ', $allowed) . '.']);
        }
        return $value;
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }
}
