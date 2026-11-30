<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Audit\AuditLogger;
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
 * Accounts Receivable (AR) Ledger & Transactional Payment Posting controller.
 * Supports Cash, GCash, Bank Transfer, and Other methods with reference number,
 * Official Receipt / Acknowledgement Receipt (`or_number`), and mandatory `idempotency_key`
 * so network retries never create duplicate payment postings.
 */
final class PaymentController
{
    public const MAX_PER_PAGE = 50;
    public const METHODS = ['cash', 'gcash', 'bank_transfer', 'other'];
    public const STATUSES = ['posted', 'voided'];

    public function __construct(
        private readonly PDO $pdo,
        private readonly AuditLogger $audit,
    ) {
    }

    /** GET /v1/payments?q=&method=&status=&invoice_id=&customer_id=&page=1&per_page=20 */
    public function index(Request $request): Response
    {
        $businessId = Guard::businessId($request);
        $q = self::filter($request->query['q'] ?? null, 100);
        $method = self::enumFilter($request->query['method'] ?? null, self::METHODS, 'method');
        $status = self::enumFilter($request->query['status'] ?? null, self::STATUSES, 'status');
        $invoiceId = isset($request->query['invoice_id']) && $request->query['invoice_id'] !== ''
            ? self::positiveInt((string) $request->query['invoice_id'], 'invoice_id', 999_999_999)
            : null;
        $customerId = isset($request->query['customer_id']) && $request->query['customer_id'] !== ''
            ? self::positiveInt((string) $request->query['customer_id'], 'customer_id', 999_999_999)
            : null;
        $page = self::positiveInt($request->query['page'] ?? '1', 'page', 10000);
        $perPage = self::positiveInt($request->query['per_page'] ?? '20', 'per_page', self::MAX_PER_PAGE);

        $where = ['p.business_id = :business_id', 'p.is_deleted = 0', 'i.is_deleted = 0', 'c.is_deleted = 0'];
        $params = ['business_id' => $businessId];

        if ($q !== null) {
            $like = '%' . self::escapeLike($q) . '%';
            $where[] = "(i.invoice_number LIKE :q1 ESCAPE '!' OR c.full_name LIKE :q2 ESCAPE '!' OR c.customer_code LIKE :q3 ESCAPE '!' OR p.or_number LIKE :q4 ESCAPE '!' OR p.reference_number LIKE :q5 ESCAPE '!')";
            $params['q1'] = $like;
            $params['q2'] = $like;
            $params['q3'] = $like;
            $params['q4'] = $like;
            $params['q5'] = $like;
        }
        if ($method !== null) {
            $where[] = 'p.method = :method';
            $params['method'] = $method;
        }
        if ($status !== null) {
            $where[] = 'p.status = :status';
            $params['status'] = $status;
        }
        if ($invoiceId !== null) {
            $where[] = 'p.invoice_id = :invoice_id';
            $params['invoice_id'] = $invoiceId;
        }
        if ($customerId !== null) {
            $where[] = 'p.customer_id = :customer_id';
            $params['customer_id'] = $customerId;
        }

        $whereSql = implode(' AND ', $where);
        $joins = 'FROM payments p
                  INNER JOIN invoices i ON i.business_id = p.business_id AND i.id = p.invoice_id
                  INNER JOIN customers c ON c.business_id = p.business_id AND c.id = p.customer_id';

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) {$joins} WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $sumStmt = $this->pdo->prepare(
            "SELECT
                COALESCE(SUM(amount), 0) AS total_posted,
                COUNT(*) AS payment_count,
                COALESCE(SUM(CASE WHEN method = 'cash' THEN amount ELSE 0 END), 0) AS cash_total,
                COALESCE(SUM(CASE WHEN method = 'gcash' THEN amount ELSE 0 END), 0) AS gcash_total,
                COALESCE(SUM(CASE WHEN method = 'bank_transfer' THEN amount ELSE 0 END), 0) AS bank_transfer_total
             FROM payments
             WHERE business_id = :business_id AND is_deleted = 0 AND status = 'posted'"
        );
        $sumStmt->execute(['business_id' => $businessId]);
        $summary = $sumStmt->fetch() ?: [];

        $stmt = $this->pdo->prepare(
            "SELECT p.id, p.business_id, p.invoice_id, p.customer_id, p.payment_date, p.amount, p.currency,
                    p.method, p.reference_number, p.or_number, p.idempotency_key, p.status,
                    p.voided_at, p.void_reason, p.notes, p.created_at,
                    i.invoice_number, i.document_type, i.total_amount AS invoice_total_amount,
                    i.balance_due AS invoice_balance_due, i.status AS invoice_status,
                    c.full_name AS customer_name, c.customer_code, c.phone AS customer_phone
             {$joins}
             WHERE {$whereSql}
             ORDER BY p.payment_date DESC, p.id DESC
             LIMIT :limit OFFSET :offset"
        );
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue('limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue('offset', ($page - 1) * $perPage, PDO::PARAM_INT);
        $stmt->execute();

        $items = array_map([self::class, 'formatPaymentRow'], $stmt->fetchAll());

        return Response::ok($items, [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => max(1, (int) ceil($total / $perPage)),
            'summary' => [
                'total_posted' => round((float) ($summary['total_posted'] ?? 0), 2),
                'payment_count' => (int) ($summary['payment_count'] ?? 0),
                'cash_total' => round((float) ($summary['cash_total'] ?? 0), 2),
                'gcash_total' => round((float) ($summary['gcash_total'] ?? 0), 2),
                'bank_transfer_total' => round((float) ($summary['bank_transfer_total'] ?? 0), 2),
            ],
        ]);
    }

    /** GET /v1/invoices/{invoice_id}/payments */
    public function invoicePayments(Request $request): Response
    {
        $businessId = Guard::businessId($request);
        $invoiceId = self::routeId($request->params['invoice_id'] ?? '');
        $this->assertInvoiceExists($businessId, $invoiceId);

        $stmt = $this->pdo->prepare(
            'SELECT p.id, p.business_id, p.invoice_id, p.customer_id, p.payment_date, p.amount, p.currency,
                    p.method, p.reference_number, p.or_number, p.idempotency_key, p.status,
                    p.voided_at, p.void_reason, p.notes, p.created_at,
                    i.invoice_number, i.document_type, i.total_amount AS invoice_total_amount,
                    i.balance_due AS invoice_balance_due, i.status AS invoice_status,
                    c.full_name AS customer_name, c.customer_code, c.phone AS customer_phone
             FROM payments p
             INNER JOIN invoices i ON i.business_id = p.business_id AND i.id = p.invoice_id
             INNER JOIN customers c ON c.business_id = p.business_id AND c.id = p.customer_id
             WHERE p.business_id = :business_id AND p.invoice_id = :invoice_id AND p.is_deleted = 0
             ORDER BY p.payment_date DESC, p.id DESC'
        );
        $stmt->execute(['business_id' => $businessId, 'invoice_id' => $invoiceId]);
        $items = array_map([self::class, 'formatPaymentRow'], $stmt->fetchAll());

        return Response::ok($items);
    }

    /** POST /v1/invoices/{invoice_id}/payments */
    public function store(Request $request): Response
    {
        $ctx = Guard::auth($request);
        $businessId = Guard::businessId($request);
        $invoiceId = self::routeId($request->params['invoice_id'] ?? '');
        $body = $request->json();
        $in = new Input($body);

        $paymentDate = self::parseDate($body['payment_date'] ?? null, 'payment_date', true, $in);
        $amount = self::parsePositiveMoney($body['amount'] ?? null, 'amount', $in);
        $method = $in->oneOf('method', self::METHODS);
        $referenceNumber = $in->string('reference_number', false, 100);
        $orNumber = $in->string('or_number', false, 50);
        $notes = $in->string('notes', false, 1000);

        $headerKey = $request->header('idempotency-key');
        $bodyKey = is_string($body['idempotency_key'] ?? null) ? trim($body['idempotency_key']) : '';
        $idempotencyKey = $headerKey !== null && trim($headerKey) !== '' ? trim($headerKey) : $bodyKey;

        if ($idempotencyKey === '' || preg_match('/^[A-Za-z0-9._:-]{8,100}$/', $idempotencyKey) !== 1) {
            $in->addError('idempotency_key', 'A valid Idempotency-Key (8–100 alphanumeric/hyphen characters) is required.');
        }

        $in->validate();

        // Check for idempotent replay before opening transaction
        $existingPayment = $this->findByIdempotencyKey($businessId, $idempotencyKey);
        if ($existingPayment !== null) {
            if ((int) $existingPayment['invoice_id'] !== $invoiceId) {
                throw new HttpException(409, 'idempotency_key_conflict', 'Idempotency-Key was already used for a different invoice.');
            }
            $invoiceCtl = new InvoiceController($this->pdo, $this->audit);
            return Response::ok([
                'payment' => self::formatPaymentRow($existingPayment),
                'invoice' => $invoiceCtl->fetchFullInvoice($businessId, $invoiceId),
            ], ['idempotent_replay' => true], 200);
        }

        $this->pdo->beginTransaction();
        try {
            // Lock the invoice row inside the transaction to prevent concurrent overpayments
            $invStmt = $this->pdo->prepare(
                'SELECT i.*, c.full_name AS customer_name, c.customer_code, c.phone AS customer_phone
                 FROM invoices i
                 INNER JOIN customers c ON c.business_id = i.business_id AND c.id = i.customer_id
                 WHERE i.business_id = :business_id AND i.id = :id AND i.is_deleted = 0
                 LIMIT 1
                 FOR UPDATE'
            );
            $invStmt->execute(['business_id' => $businessId, 'id' => $invoiceId]);
            $invoice = $invStmt->fetch();
            if ($invoice === false) {
                $this->pdo->rollBack();
                throw HttpException::notFound('Invoice not found.');
            }

            // Re-check idempotency key inside lock in case of a concurrent race
            $existingInside = $this->findByIdempotencyKey($businessId, $idempotencyKey);
            if ($existingInside !== null) {
                $this->pdo->commit();
                if ((int) $existingInside['invoice_id'] !== $invoiceId) {
                    throw new HttpException(409, 'idempotency_key_conflict', 'Idempotency-Key was already used for a different invoice.');
                }
                $invoiceCtl = new InvoiceController($this->pdo, $this->audit);
                return Response::ok([
                    'payment' => self::formatPaymentRow($existingInside),
                    'invoice' => $invoiceCtl->fetchFullInvoice($businessId, $invoiceId),
                ], ['idempotent_replay' => true], 200);
            }

            if (!in_array($invoice['status'], ['issued', 'partially_paid'], true)) {
                $this->pdo->rollBack();
                throw HttpException::validation([
                    'status' => 'Payments can only be posted to issued or partially paid invoices.',
                ]);
            }

            $currentBalance = round((float) $invoice['balance_due'], 2);
            if ($amount > $currentBalance) {
                $this->pdo->rollBack();
                throw HttpException::validation([
                    'amount' => sprintf('Payment amount (%.2f) cannot exceed remaining balance due (%.2f).', $amount, $currentBalance),
                ]);
            }

            $newAmountPaid = round((float) $invoice['amount_paid'] + $amount, 2);
            $newBalanceDue = max(0.0, round((float) $invoice['total_amount'] - $newAmountPaid, 2));
            $newInvoiceStatus = $newBalanceDue <= 0.00 ? 'paid' : 'partially_paid';

            $insertStmt = $this->pdo->prepare(
                "INSERT INTO payments (
                    business_id, invoice_id, customer_id, payment_date, amount, currency,
                    method, reference_number, or_number, idempotency_key, status, notes, created_by
                 ) VALUES (
                    :business_id, :invoice_id, :customer_id, :payment_date, :amount, :currency,
                    :method, :reference_number, :or_number, :idempotency_key, 'posted', :notes, :created_by
                 )"
            );
            $insertStmt->execute([
                'business_id' => $businessId,
                'invoice_id' => $invoiceId,
                'customer_id' => (int) $invoice['customer_id'],
                'payment_date' => $paymentDate,
                'amount' => $amount,
                'currency' => $invoice['currency'],
                'method' => $method,
                'reference_number' => $referenceNumber,
                'or_number' => $orNumber,
                'idempotency_key' => $idempotencyKey,
                'notes' => $notes,
                'created_by' => $ctx->userId,
            ]);
            $paymentId = (int) $this->pdo->lastInsertId();

            $updateInv = $this->pdo->prepare(
                'UPDATE invoices
                 SET amount_paid = :amount_paid,
                     balance_due = :balance_due,
                     status = :status,
                     updated_by = :actor
                 WHERE business_id = :business_id AND id = :id AND is_deleted = 0'
            );
            $updateInv->execute([
                'amount_paid' => $newAmountPaid,
                'balance_due' => $newBalanceDue,
                'status' => $newInvoiceStatus,
                'actor' => $ctx->userId,
                'business_id' => $businessId,
                'id' => $invoiceId,
            ]);

            $this->audit->log('payment.posted', [
                'business_id' => $businessId,
                'user_id' => $ctx->userId,
                'entity_type' => 'payment',
                'entity_id' => $paymentId,
                'new' => [
                    'invoice_id' => $invoiceId,
                    'invoice_number' => $invoice['invoice_number'],
                    'amount' => $amount,
                    'method' => $method,
                    'or_number' => $orNumber,
                    'reference_number' => $referenceNumber,
                    'new_amount_paid' => $newAmountPaid,
                    'new_balance_due' => $newBalanceDue,
                    'new_invoice_status' => $newInvoiceStatus,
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

        $paymentRow = $this->findPaymentById($businessId, $paymentId);
        $invoiceCtl = new InvoiceController($this->pdo, $this->audit);

        return Response::ok([
            'payment' => self::formatPaymentRow($paymentRow),
            'invoice' => $invoiceCtl->fetchFullInvoice($businessId, $invoiceId),
        ], ['idempotent_replay' => false], 201);
    }

    /** @return array<string, mixed>|null */
    private function findByIdempotencyKey(int $businessId, string $key): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT p.id, p.business_id, p.invoice_id, p.customer_id, p.payment_date, p.amount, p.currency,
                    p.method, p.reference_number, p.or_number, p.idempotency_key, p.status,
                    p.voided_at, p.void_reason, p.notes, p.created_at,
                    i.invoice_number, i.document_type, i.total_amount AS invoice_total_amount,
                    i.balance_due AS invoice_balance_due, i.status AS invoice_status,
                    c.full_name AS customer_name, c.customer_code, c.phone AS customer_phone
             FROM payments p
             INNER JOIN invoices i ON i.business_id = p.business_id AND i.id = p.invoice_id
             INNER JOIN customers c ON c.business_id = p.business_id AND c.id = p.customer_id
             WHERE p.business_id = :business_id AND p.idempotency_key = :key AND p.is_deleted = 0
             LIMIT 1'
        );
        $stmt->execute(['business_id' => $businessId, 'key' => $key]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /** @return array<string, mixed> */
    private function findPaymentById(int $businessId, int $id): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT p.id, p.business_id, p.invoice_id, p.customer_id, p.payment_date, p.amount, p.currency,
                    p.method, p.reference_number, p.or_number, p.idempotency_key, p.status,
                    p.voided_at, p.void_reason, p.notes, p.created_at,
                    i.invoice_number, i.document_type, i.total_amount AS invoice_total_amount,
                    i.balance_due AS invoice_balance_due, i.status AS invoice_status,
                    c.full_name AS customer_name, c.customer_code, c.phone AS customer_phone
             FROM payments p
             INNER JOIN invoices i ON i.business_id = p.business_id AND i.id = p.invoice_id
             INNER JOIN customers c ON c.business_id = p.business_id AND c.id = p.customer_id
             WHERE p.business_id = :business_id AND p.id = :id AND p.is_deleted = 0
             LIMIT 1'
        );
        $stmt->execute(['business_id' => $businessId, 'id' => $id]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw HttpException::notFound('Payment not found.');
        }
        return $row;
    }

    private function assertInvoiceExists(int $businessId, int $invoiceId): void
    {
        $stmt = $this->pdo->prepare('SELECT id FROM invoices WHERE business_id = :business_id AND id = :id AND is_deleted = 0 LIMIT 1');
        $stmt->execute(['business_id' => $businessId, 'id' => $invoiceId]);
        if ($stmt->fetch() === false) {
            throw HttpException::notFound('Invoice not found.');
        }
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    public static function formatPaymentRow(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'business_id' => (int) $row['business_id'],
            'invoice_id' => (int) $row['invoice_id'],
            'customer_id' => (int) $row['customer_id'],
            'payment_date' => $row['payment_date'],
            'amount' => round((float) $row['amount'], 2),
            'currency' => $row['currency'],
            'method' => $row['method'],
            'reference_number' => $row['reference_number'],
            'or_number' => $row['or_number'],
            'idempotency_key' => $row['idempotency_key'],
            'status' => $row['status'],
            'voided_at' => Time::iso($row['voided_at'] ?? null),
            'void_reason' => $row['void_reason'] ?? null,
            'notes' => $row['notes'],
            'created_at' => Time::iso($row['created_at'] ?? null),
            'invoice_number' => $row['invoice_number'] ?? null,
            'document_type' => $row['document_type'] ?? null,
            'invoice_total_amount' => isset($row['invoice_total_amount']) ? round((float) $row['invoice_total_amount'], 2) : null,
            'invoice_balance_due' => isset($row['invoice_balance_due']) ? round((float) $row['invoice_balance_due'], 2) : null,
            'invoice_status' => $row['invoice_status'] ?? null,
            'customer_name' => $row['customer_name'] ?? null,
            'customer_code' => $row['customer_code'] ?? null,
            'customer_phone' => $row['customer_phone'] ?? null,
        ];
    }

    private static function parsePositiveMoney(mixed $raw, string $field, Input $in): ?float
    {
        if ($raw === null || $raw === '') {
            $in->addError($field, 'Payment amount is required.');
            return null;
        }
        if (is_int($raw) || is_float($raw)) {
            $val = (float) $raw;
        } elseif (is_string($raw) && is_numeric(trim($raw))) {
            $val = (float) trim($raw);
        } else {
            $in->addError($field, 'Enter a valid positive payment amount.');
            return null;
        }
        if (!is_finite($val) || $val <= 0 || $val > 99_999_999.99) {
            $in->addError($field, 'Payment amount must be greater than 0.');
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
