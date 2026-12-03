<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Audit\AuditLogger;
use App\Auth\AuthContext as Role;
use App\Auth\Guard;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Support\Input;
use App\Support\Time;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

/**
 * Transactional Sales, Job Orders & Invoicing controller.
 * Combines AC unit sales (`unit_sale`), servicing (`service`), parts (`parts`), and other items
 * to generate customer bills and initial Accounts Receivable (`balance_due`) balances.
 */
final class InvoiceController
{
    public const MAX_PER_PAGE = 50;
    public const MAX_ITEMS = 50;
    public const DOCUMENT_TYPES = ['invoice', 'job_order'];
    public const STATUSES = ['draft', 'issued', 'partially_paid', 'paid', 'void'];
    public const ITEM_TYPES = ['unit_sale', 'service', 'parts', 'other'];

    public function __construct(
        private readonly PDO $pdo,
        private readonly AuditLogger $audit,
    ) {
    }

    /** GET /v1/invoices?q=&status=&document_type=&customer_id=&page=1&per_page=20 */
    public function index(Request $request): Response
    {
        $businessId = Guard::businessId($request);
        $q = self::filter($request->query['q'] ?? null, 100);
        $status = self::enumFilter($request->query['status'] ?? null, self::STATUSES, 'status');
        $payable = ($request->query['payable'] ?? null) === '1' || ($request->query['payable'] ?? null) === 'true';
        $docType = self::enumFilter($request->query['document_type'] ?? null, self::DOCUMENT_TYPES, 'document_type');
        $customerId = isset($request->query['customer_id']) && $request->query['customer_id'] !== ''
            ? self::positiveInt((string) $request->query['customer_id'], 'customer_id', 999_999_999)
            : null;
        $page = self::positiveInt($request->query['page'] ?? '1', 'page', 10000);
        $perPage = self::positiveInt($request->query['per_page'] ?? '20', 'per_page', self::MAX_PER_PAGE);

        $where = ['i.business_id = :business_id', 'i.is_deleted = 0', 'c.is_deleted = 0'];
        $params = ['business_id' => $businessId];

        if ($q !== null) {
            $like = '%' . self::escapeLike($q) . '%';
            $where[] = "(i.invoice_number LIKE :q1 ESCAPE '!' OR c.full_name LIKE :q2 ESCAPE '!' OR c.customer_code LIKE :q3 ESCAPE '!')";
            $params['q1'] = $like;
            $params['q2'] = $like;
            $params['q3'] = $like;
        }
        if ($status !== null) {
            $where[] = 'i.status = :status';
            $params['status'] = $status;
        }
        if ($payable) {
            $where[] = "i.status IN ('issued', 'partially_paid') AND i.balance_due > 0";
        }
        if ($docType !== null) {
            $where[] = 'i.document_type = :document_type';
            $params['document_type'] = $docType;
        }
        if ($customerId !== null) {
            $where[] = 'i.customer_id = :customer_id';
            $params['customer_id'] = $customerId;
        }

        $whereSql = implode(' AND ', $where);
        $joins = 'FROM invoices i INNER JOIN customers c ON c.business_id = i.business_id AND c.id = i.customer_id';

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) {$joins} WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        // Tenant AR summary across all active (issued, partially_paid, paid) bills
        $sumStmt = $this->pdo->prepare(
            "SELECT
                COALESCE(SUM(total_amount), 0) AS total_billed,
                COALESCE(SUM(amount_paid), 0) AS total_collected,
                COALESCE(SUM(balance_due), 0) AS total_ar_balance
             FROM invoices
             WHERE business_id = :business_id AND is_deleted = 0 AND status IN ('issued', 'partially_paid', 'paid')"
        );
        $sumStmt->execute(['business_id' => $businessId]);
        $summary = $sumStmt->fetch() ?: [];

        $stmt = $this->pdo->prepare(
            "SELECT i.id, i.business_id, i.customer_id, i.invoice_number, i.document_type, i.status,
                    i.issue_date, i.due_date, i.currency, i.subtotal, i.discount_total, i.tax_total,
                    i.total_amount, i.amount_paid, i.balance_due, i.notes, i.issued_at, i.voided_at,
                    i.void_reason, i.created_at,
                    c.full_name AS customer_name, c.customer_code, c.phone AS customer_phone,
                    (SELECT COUNT(*) FROM invoice_items ii WHERE ii.business_id = i.business_id AND ii.invoice_id = i.id AND ii.is_deleted = 0) AS item_count
             {$joins}
             WHERE {$whereSql}
             ORDER BY i.issue_date DESC, i.id DESC
             LIMIT :limit OFFSET :offset"
        );
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue('limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue('offset', ($page - 1) * $perPage, PDO::PARAM_INT);
        $stmt->execute();

        $items = array_map([self::class, 'formatInvoiceRow'], $stmt->fetchAll());

        return Response::ok($items, [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => max(1, (int) ceil($total / $perPage)),
            'summary' => [
                'total_billed' => round((float) ($summary['total_billed'] ?? 0), 2),
                'total_collected' => round((float) ($summary['total_collected'] ?? 0), 2),
                'total_ar_balance' => round((float) ($summary['total_ar_balance'] ?? 0), 2),
            ],
        ]);
    }

    /** GET /v1/invoices/{id} */
    public function show(Request $request): Response
    {
        $businessId = Guard::businessId($request);
        $id = self::routeId($request->params['id'] ?? '');
        return Response::ok($this->fetchFullInvoice($businessId, $id));
    }

    /** POST /v1/invoices */
    public function store(Request $request): Response
    {
        $ctx = Guard::auth($request);
        $businessId = Guard::businessId($request);
        $body = $request->json();
        $in = new Input($body);

        $customerId = self::validateCustomerId($body['customer_id'] ?? null, $businessId, $this->pdo, $in);
        $docType = $in->oneOf('document_type', self::DOCUMENT_TYPES, 'invoice');
        $status = $in->oneOf('status', ['draft', 'issued'], 'issued');
        $issueDate = self::parseDate($body['issue_date'] ?? null, 'issue_date', true, $in);
        $dueDate = self::parseDate($body['due_date'] ?? null, 'due_date', false, $in);
        if ($issueDate !== null && $dueDate !== null && $dueDate < $issueDate) {
            $in->addError('due_date', 'Due date cannot be earlier than the issue date.');
        }
        $taxTotal = self::parseMoney($body['tax_total'] ?? 0, 'tax_total', false, $in) ?? 0.0;
        $notes = $in->string('notes', false, 2000);

        $rawItems = $body['items'] ?? null;
        $cleanItems = [];
        $subtotal = 0.0;
        $discountTotal = 0.0;

        if (!is_array($rawItems) || !array_is_list($rawItems) || $rawItems === []) {
            $in->addError('items', 'Add at least one line item to the invoice.');
        } elseif (count($rawItems) > self::MAX_ITEMS) {
            $in->addError('items', 'At most ' . self::MAX_ITEMS . ' line items are allowed per invoice.');
        } else {
            foreach ($rawItems as $idx => $raw) {
                if (!is_array($raw)) {
                    $in->addError("items.{$idx}", 'Invalid line item.');
                    continue;
                }
                $itemType = is_string($raw['item_type'] ?? null) ? trim($raw['item_type']) : '';
                if (!in_array($itemType, self::ITEM_TYPES, true)) {
                    $in->addError("items.{$idx}.item_type", 'Choose one of: ' . implode(', ', self::ITEM_TYPES) . '.');
                }
                $desc = is_string($raw['description'] ?? null) ? trim($raw['description']) : '';
                if ($desc === '' || mb_strlen($desc) > 255) {
                    $in->addError("items.{$idx}.description", 'Description is required (1–255 characters).');
                }
                $qty = self::parsePositiveQuantity($raw['quantity'] ?? null, "items.{$idx}.quantity", $in);
                $unitPrice = self::parseMoney($raw['unit_price'] ?? null, "items.{$idx}.unit_price", true, $in);
                $discount = self::parseMoney($raw['discount_amount'] ?? 0, "items.{$idx}.discount_amount", false, $in) ?? 0.0;

                $unitId = null;
                if (isset($raw['customer_unit_id']) && $raw['customer_unit_id'] !== null && $raw['customer_unit_id'] !== '') {
                    $unitId = self::validateCustomerUnit($raw['customer_unit_id'], $businessId, $customerId, $this->pdo, "items.{$idx}.customer_unit_id", $in);
                }

                $serviceLogId = null;
                if (isset($raw['service_log_id']) && $raw['service_log_id'] !== null && $raw['service_log_id'] !== '') {
                    $serviceLogId = self::validateServiceLog($raw['service_log_id'], $businessId, $customerId, $this->pdo, "items.{$idx}.service_log_id", $in);
                }

                if ($qty === null || $unitPrice === null || $desc === '' || !in_array($itemType, self::ITEM_TYPES, true)) {
                    continue;
                }

                $gross = round($qty * $unitPrice, 2);
                if ($discount > $gross) {
                    $in->addError("items.{$idx}.discount_amount", 'Discount cannot exceed line item subtotal.');
                    continue;
                }
                $lineTotal = round($gross - $discount, 2);
                $subtotal = round($subtotal + $gross, 2);
                $discountTotal = round($discountTotal + $discount, 2);

                $cleanItems[] = [
                    'item_type' => $itemType,
                    'customer_unit_id' => $unitId,
                    'service_log_id' => $serviceLogId,
                    'description' => $desc,
                    'quantity' => $qty,
                    'unit_price' => $unitPrice,
                    'discount_amount' => $discount,
                    'line_total' => $lineTotal,
                    'sort_order' => $idx,
                ];
            }
        }

        $in->validate();

        $totalAmount = round($subtotal - $discountTotal + $taxTotal, 2);
        $balanceDue = $totalAmount;

        $currStmt = $this->pdo->prepare('SELECT currency FROM businesses WHERE id = :id LIMIT 1');
        $currStmt->execute(['id' => $businessId]);
        $currency = (string) ($currStmt->fetchColumn() ?: 'PHP');

        $tz = new DateTimeZone('Asia/Manila');
        $nowSql = (new DateTimeImmutable('now', $tz))->format('Y-m-d H:i:s');
        $year = substr((string) $issueDate, 0, 4);
        $prefix = $docType === 'job_order' ? 'JO' : 'INV';

        $this->pdo->beginTransaction();
        try {
            $tempNumber = $prefix . '-TMP-' . bin2hex(random_bytes(6));
            $invStmt = $this->pdo->prepare(
                'INSERT INTO invoices (
                    business_id, customer_id, invoice_number, document_type, status,
                    issue_date, due_date, currency, subtotal, discount_total, tax_total,
                    total_amount, amount_paid, balance_due, notes, issued_at, created_by
                 ) VALUES (
                    :business_id, :customer_id, :invoice_number, :document_type, :status,
                    :issue_date, :due_date, :currency, :subtotal, :discount_total, :tax_total,
                    :total_amount, 0.00, :balance_due, :notes, :issued_at, :created_by
                 )'
            );
            $invStmt->execute([
                'business_id' => $businessId,
                'customer_id' => $customerId,
                'invoice_number' => $tempNumber,
                'document_type' => $docType,
                'status' => $status,
                'issue_date' => $issueDate,
                'due_date' => $dueDate,
                'currency' => $currency,
                'subtotal' => $subtotal,
                'discount_total' => $discountTotal,
                'tax_total' => $taxTotal,
                'total_amount' => $totalAmount,
                'balance_due' => $balanceDue,
                'notes' => $notes,
                'issued_at' => $status === 'issued' ? $nowSql : null,
                'created_by' => $ctx->userId,
            ]);

            $invoiceId = (int) $this->pdo->lastInsertId();
            $finalNumber = sprintf('%s-%s-%04d', $prefix, $year, $invoiceId);

            $this->pdo->prepare('UPDATE invoices SET invoice_number = :num WHERE business_id = :business_id AND id = :id')
                ->execute(['num' => $finalNumber, 'business_id' => $businessId, 'id' => $invoiceId]);

            $itemStmt = $this->pdo->prepare(
                'INSERT INTO invoice_items (
                    business_id, invoice_id, item_type, customer_unit_id, service_log_id,
                    description, quantity, unit_price, discount_amount, line_total, sort_order, created_by
                 ) VALUES (
                    :business_id, :invoice_id, :item_type, :customer_unit_id, :service_log_id,
                    :description, :quantity, :unit_price, :discount_amount, :line_total, :sort_order, :created_by
                 )'
            );

            $linkServiceStmt = $this->pdo->prepare(
                'UPDATE service_logs SET invoice_id = :invoice_id, updated_by = :actor
                 WHERE business_id = :business_id AND id = :service_log_id AND is_deleted = 0'
            );

            foreach ($cleanItems as $item) {
                $itemStmt->execute([
                    'business_id' => $businessId,
                    'invoice_id' => $invoiceId,
                    'item_type' => $item['item_type'],
                    'customer_unit_id' => $item['customer_unit_id'],
                    'service_log_id' => $item['service_log_id'],
                    'description' => $item['description'],
                    'quantity' => $item['quantity'],
                    'unit_price' => $item['unit_price'],
                    'discount_amount' => $item['discount_amount'],
                    'line_total' => $item['line_total'],
                    'sort_order' => $item['sort_order'],
                    'created_by' => $ctx->userId,
                ]);
                if ($item['service_log_id'] !== null) {
                    $linkServiceStmt->execute([
                        'invoice_id' => $invoiceId,
                        'actor' => $ctx->userId,
                        'business_id' => $businessId,
                        'service_log_id' => $item['service_log_id'],
                    ]);
                }
            }

            $this->audit->log('invoice.created', [
                'business_id' => $businessId,
                'user_id' => $ctx->userId,
                'entity_type' => 'invoice',
                'entity_id' => $invoiceId,
                'new' => [
                    'invoice_number' => $finalNumber,
                    'customer_id' => $customerId,
                    'document_type' => $docType,
                    'status' => $status,
                    'total_amount' => $totalAmount,
                    'balance_due' => $balanceDue,
                    'item_count' => count($cleanItems),
                ],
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

        return Response::ok($this->fetchFullInvoice($businessId, $invoiceId), null, 201);
    }

    /** PATCH /v1/invoices/{id}/status  { status: 'issued' | 'void', reason? } */
    public function updateStatus(Request $request): Response
    {
        $ctx = Guard::auth($request);
        $businessId = Guard::businessId($request);
        $id = self::routeId($request->params['id'] ?? '');
        $existing = $this->findInvoiceOrFail($businessId, $id);

        $body = $request->json();
        $in = new Input($body);
        $nextStatus = $in->oneOf('status', ['issued', 'void']);
        $reason = $in->string('reason', false, 255);
        $in->validate();

        if ($nextStatus === 'void' && !in_array($ctx->role, [Role::SUPER_ADMIN, Role::BUSINESS_ADMIN], true)) {
            throw HttpException::forbidden('Only business administrators can void an invoice.');
        }

        // Lock the invoice row (same lock PaymentController::store takes) so a payment cannot commit
        // between the status/amount check and the update; checks below use the locked, current row.
        $this->pdo->beginTransaction();
        try {
            $lock = $this->pdo->prepare(
                'SELECT status, amount_paid, balance_due FROM invoices
                 WHERE business_id = :business_id AND id = :id AND is_deleted = 0
                 LIMIT 1 FOR UPDATE'
            );
            $lock->execute(['business_id' => $businessId, 'id' => $id]);
            $current = $lock->fetch();
            if ($current === false) {
                throw HttpException::notFound('Invoice not found.');
            }

            if ($nextStatus === 'issued') {
                if ($current['status'] !== 'draft') {
                    throw HttpException::validation(['status' => 'Only draft invoices can be issued.']);
                }
                $this->pdo->prepare(
                    "UPDATE invoices SET status = 'issued', issued_at = COALESCE(issued_at, NOW()), updated_by = :actor
                     WHERE business_id = :business_id AND id = :id AND is_deleted = 0 AND status = 'draft'"
                )->execute(['actor' => $ctx->userId, 'business_id' => $businessId, 'id' => $id]);
            } elseif ($nextStatus === 'void') {
                if ($current['status'] === 'void') {
                    throw HttpException::validation(['status' => 'This invoice is already void.']);
                }
                if ((float) $current['amount_paid'] > 0) {
                    throw HttpException::validation(['status' => 'Invoices with posted payments cannot be voided.']);
                }
                $this->pdo->prepare(
                    "UPDATE invoices
                     SET status = 'void',
                         balance_due = 0.00,
                         voided_at = NOW(),
                         void_reason = :reason,
                         updated_by = :actor
                     WHERE business_id = :business_id AND id = :id AND is_deleted = 0 AND amount_paid = 0"
                )->execute(['reason' => $reason, 'actor' => $ctx->userId, 'business_id' => $businessId, 'id' => $id]);
            }

            $this->audit->log('invoice.status.updated', [
                'business_id' => $businessId,
                'user_id' => $ctx->userId,
                'entity_type' => 'invoice',
                'entity_id' => $id,
                'old' => ['status' => $current['status'], 'balance_due' => (float) $current['balance_due']],
                'new' => ['status' => $nextStatus, 'void_reason' => $reason],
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

        return Response::ok($this->fetchFullInvoice($businessId, $id));
    }

    /** @return array<string, mixed> */
    private function findInvoiceOrFail(int $businessId, int $id): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT i.*, c.full_name AS customer_name, c.customer_code, c.phone AS customer_phone, c.email AS customer_email,
                    c.address_line AS customer_address_line, c.barangay AS customer_barangay, c.city AS customer_city
             FROM invoices i
             INNER JOIN customers c ON c.business_id = i.business_id AND c.id = i.customer_id
             WHERE i.business_id = :business_id AND i.id = :id AND i.is_deleted = 0
             LIMIT 1'
        );
        $stmt->execute(['business_id' => $businessId, 'id' => $id]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw HttpException::notFound('Invoice not found.');
        }
        return $row;
    }

    /** @return array<string, mixed> */
    public function fetchFullInvoice(int $businessId, int $id): array
    {
        $row = $this->findInvoiceOrFail($businessId, $id);
        $itemsStmt = $this->pdo->prepare(
            'SELECT id, item_type, customer_unit_id, service_log_id, description, quantity, unit_price, discount_amount, line_total, sort_order
             FROM invoice_items
             WHERE business_id = :business_id AND invoice_id = :invoice_id AND is_deleted = 0
             ORDER BY sort_order ASC, id ASC'
        );
        $itemsStmt->execute(['business_id' => $businessId, 'invoice_id' => $id]);
        $items = array_map(static fn (array $it): array => [
            'id' => (int) $it['id'],
            'item_type' => $it['item_type'],
            'customer_unit_id' => $it['customer_unit_id'] === null ? null : (int) $it['customer_unit_id'],
            'service_log_id' => $it['service_log_id'] === null ? null : (int) $it['service_log_id'],
            'description' => $it['description'],
            'quantity' => round((float) $it['quantity'], 2),
            'unit_price' => round((float) $it['unit_price'], 2),
            'discount_amount' => round((float) $it['discount_amount'], 2),
            'line_total' => round((float) $it['line_total'], 2),
            'sort_order' => (int) $it['sort_order'],
        ], $itemsStmt->fetchAll());

        $formatted = self::formatInvoiceRow($row);
        $formatted['customer_email'] = $row['customer_email'] ?? null;
        $formatted['customer_address'] = implode(', ', array_filter([
            $row['customer_address_line'] ?? null,
            $row['customer_barangay'] ?? null,
            $row['customer_city'] ?? null,
        ]));
        $formatted['item_count'] = count($items);
        $formatted['items'] = $items;

        $payStmt = $this->pdo->prepare(
            'SELECT id, payment_date, amount, currency, method, reference_number, or_number, status, notes, created_at
             FROM payments
             WHERE business_id = :business_id AND invoice_id = :invoice_id AND is_deleted = 0
             ORDER BY payment_date DESC, id DESC'
        );
        $payStmt->execute(['business_id' => $businessId, 'invoice_id' => $id]);
        $formatted['payments'] = array_map(static fn (array $p): array => [
            'id' => (int) $p['id'],
            'payment_date' => $p['payment_date'],
            'amount' => round((float) $p['amount'], 2),
            'currency' => $p['currency'],
            'method' => $p['method'],
            'reference_number' => $p['reference_number'],
            'or_number' => $p['or_number'],
            'status' => $p['status'],
            'notes' => $p['notes'],
            'created_at' => Time::iso($p['created_at'] ?? null),
        ], $payStmt->fetchAll());

        return $formatted;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    public static function formatInvoiceRow(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'business_id' => (int) $row['business_id'],
            'customer_id' => (int) $row['customer_id'],
            'invoice_number' => $row['invoice_number'],
            'document_type' => $row['document_type'],
            'status' => $row['status'],
            'issue_date' => $row['issue_date'],
            'due_date' => $row['due_date'],
            'currency' => $row['currency'],
            'subtotal' => round((float) $row['subtotal'], 2),
            'discount_total' => round((float) $row['discount_total'], 2),
            'tax_total' => round((float) $row['tax_total'], 2),
            'total_amount' => round((float) $row['total_amount'], 2),
            'amount_paid' => round((float) $row['amount_paid'], 2),
            'balance_due' => round((float) $row['balance_due'], 2),
            'notes' => $row['notes'],
            'issued_at' => Time::iso($row['issued_at'] ?? null),
            'voided_at' => Time::iso($row['voided_at'] ?? null),
            'void_reason' => $row['void_reason'],
            'created_at' => Time::iso($row['created_at'] ?? null),
            'customer_name' => $row['customer_name'] ?? null,
            'customer_code' => $row['customer_code'] ?? null,
            'customer_phone' => $row['customer_phone'] ?? null,
            'item_count' => (int) ($row['item_count'] ?? 0),
        ];
    }

    private static function validateCustomerId(mixed $raw, int $businessId, PDO $pdo, Input $in): int
    {
        if (!is_int($raw) && (!is_string($raw) || preg_match('/^[1-9]\d{0,18}$/', $raw) !== 1)) {
            $in->addError('customer_id', 'Select a valid customer.');
            return 0;
        }
        $cid = (int) $raw;
        $stmt = $pdo->prepare('SELECT id FROM customers WHERE business_id = :business_id AND id = :id AND is_deleted = 0 LIMIT 1');
        $stmt->execute(['business_id' => $businessId, 'id' => $cid]);
        if ($stmt->fetch() === false) {
            $in->addError('customer_id', 'Customer not found in this business.');
            return 0;
        }
        return $cid;
    }

    private static function validateCustomerUnit(mixed $raw, int $businessId, int $customerId, PDO $pdo, string $field, Input $in): ?int
    {
        if (!is_int($raw) && (!is_string($raw) || preg_match('/^[1-9]\d{0,18}$/', $raw) !== 1)) {
            $in->addError($field, 'Invalid AC unit reference.');
            return null;
        }
        $uid = (int) $raw;
        $stmt = $pdo->prepare('SELECT id FROM customer_units WHERE business_id = :business_id AND customer_id = :customer_id AND id = :id AND is_deleted = 0 LIMIT 1');
        $stmt->execute(['business_id' => $businessId, 'customer_id' => $customerId, 'id' => $uid]);
        if ($stmt->fetch() === false) {
            $in->addError($field, 'AC unit does not belong to this customer.');
            return null;
        }
        return $uid;
    }

    private static function validateServiceLog(mixed $raw, int $businessId, int $customerId, PDO $pdo, string $field, Input $in): ?int
    {
        if (!is_int($raw) && (!is_string($raw) || preg_match('/^[1-9]\d{0,18}$/', $raw) !== 1)) {
            $in->addError($field, 'Invalid service log reference.');
            return null;
        }
        $sid = (int) $raw;
        $stmt = $pdo->prepare('SELECT id FROM service_logs WHERE business_id = :business_id AND customer_id = :customer_id AND id = :id AND is_deleted = 0 LIMIT 1');
        $stmt->execute(['business_id' => $businessId, 'customer_id' => $customerId, 'id' => $sid]);
        if ($stmt->fetch() === false) {
            $in->addError($field, 'Service log does not belong to this customer.');
            return null;
        }
        return $sid;
    }

    private static function parsePositiveQuantity(mixed $raw, string $field, Input $in): ?float
    {
        if (is_int($raw) || is_float($raw)) {
            $val = (float) $raw;
        } elseif (is_string($raw) && is_numeric(trim($raw))) {
            $val = (float) trim($raw);
        } else {
            $in->addError($field, 'Quantity must be a positive number.');
            return null;
        }
        if (!is_finite($val) || $val <= 0 || $val > 999_999.99) {
            $in->addError($field, 'Quantity must be greater than 0.');
            return null;
        }
        return round($val, 2);
    }

    private static function parseMoney(mixed $raw, string $field, bool $required, Input $in): ?float
    {
        if ($raw === null || $raw === '') {
            if ($required) {
                $in->addError($field, 'Amount is required.');
            }
            return null;
        }
        if (is_int($raw) || is_float($raw)) {
            $val = (float) $raw;
        } elseif (is_string($raw) && is_numeric(trim($raw))) {
            $val = (float) trim($raw);
        } else {
            $in->addError($field, 'Must be a valid non-negative amount.');
            return null;
        }
        if (!is_finite($val) || $val < 0 || $val > 99_999_999.99) {
            $in->addError($field, 'Amount must be between 0 and 99,999,999.99.');
            return null;
        }
        return round($val, 2);
    }

    private static function parseDate(mixed $raw, string $field, bool $required, Input $in): ?string
    {
        if ($raw === null || $raw === '') {
            if ($required) {
                $in->addError($field, 'This field is required.');
            }
            return null;
        }
        if (!is_string($raw)) {
            $in->addError($field, 'Enter a valid date in YYYY-MM-DD format.');
            return null;
        }
        $trimmed = trim($raw);
        $tz = new DateTimeZone('Asia/Manila');
        $parsed = preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) === 1
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed, $tz)
            : false;
        if ($parsed === false || $parsed->format('Y-m-d') !== $trimmed) {
            $in->addError($field, 'Enter a valid date in YYYY-MM-DD format.');
            return null;
        }
        return $trimmed;
    }

    private static function routeId(string $raw): int
    {
        if (preg_match('/^[1-9]\d{0,18}$/', $raw) !== 1) {
            throw HttpException::notFound('Invoice not found.');
        }
        return (int) $raw;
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

    private static function positiveInt(mixed $value, string $field, int $max): int
    {
        if (!is_string($value) || preg_match('/^[1-9]\d{0,9}$/', $value) !== 1 || (int) $value > $max) {
            throw HttpException::validation([$field => "Must be a whole number between 1 and {$max}."]);
        }
        return (int) $value;
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }
}
