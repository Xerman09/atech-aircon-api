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

/**
 * Categorized Expense Tracker (`cogs_parts`, `fuel_field_ops`, `overhead`) with
 * magic-byte validated supplier receipt image uploads (`image/jpeg`, `image/png`, `image/webp`, <= 5MB).
 */
final class ExpenseController
{
    public const MAX_PER_PAGE = 50;
    public const CATEGORIES = ['cogs_parts', 'fuel_field_ops', 'overhead'];
    public const PAYMENT_METHODS = ['cash', 'gcash', 'bank_transfer', 'credit_card', 'other'];

    private const ALLOWED_MIME_EXT = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    public function __construct(
        private readonly PDO $pdo,
        private readonly AuditLogger $audit,
        private readonly string $uploadRoot,
        private readonly int $maxUploadBytes = 5_242_880,
    ) {
    }

    /** GET /v1/expenses?q=&category=&date_from=&date_to=&page=1&per_page=20 */
    public function index(Request $request): Response
    {
        $businessId = Guard::businessId($request);
        $q = self::filter($request->query['q'] ?? null, 100);
        $category = self::enumFilter($request->query['category'] ?? null, self::CATEGORIES, 'category');
        $dateFrom = self::queryDate($request->query['date_from'] ?? null, 'date_from');
        $dateTo = self::queryDate($request->query['date_to'] ?? null, 'date_to');
        $page = self::positiveInt($request->query['page'] ?? '1', 'page', 10000);
        $perPage = self::positiveInt($request->query['per_page'] ?? '20', 'per_page', self::MAX_PER_PAGE);

        $where = ['business_id = :business_id', 'is_deleted = 0'];
        $params = ['business_id' => $businessId];

        if ($q !== null) {
            $like = '%' . self::escapeLike($q) . '%';
            $where[] = "(description LIKE :q1 ESCAPE '!' OR supplier_name LIKE :q2 ESCAPE '!' OR subcategory LIKE :q3 ESCAPE '!' OR reference_number LIKE :q4 ESCAPE '!')";
            $params['q1'] = $like;
            $params['q2'] = $like;
            $params['q3'] = $like;
            $params['q4'] = $like;
        }
        if ($category !== null) {
            $where[] = 'category = :category';
            $params['category'] = $category;
        }
        if ($dateFrom !== null) {
            $where[] = 'expense_date >= :date_from';
            $params['date_from'] = $dateFrom;
        }
        if ($dateTo !== null) {
            $where[] = 'expense_date <= :date_to';
            $params['date_to'] = $dateTo;
        }

        $whereSql = implode(' AND ', $where);

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) FROM expenses WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $sumStmt = $this->pdo->prepare(
            "SELECT
                COALESCE(SUM(amount), 0) AS total_expenses,
                COUNT(*) AS expense_count,
                COALESCE(SUM(CASE WHEN category = 'cogs_parts' THEN amount ELSE 0 END), 0) AS cogs_parts_total,
                COALESCE(SUM(CASE WHEN category = 'fuel_field_ops' THEN amount ELSE 0 END), 0) AS fuel_field_ops_total,
                COALESCE(SUM(CASE WHEN category = 'overhead' THEN amount ELSE 0 END), 0) AS overhead_total
             FROM expenses
             WHERE {$whereSql}"
        );
        $sumStmt->execute($params);
        $summary = $sumStmt->fetch() ?: [];

        $stmt = $this->pdo->prepare(
            "SELECT id, business_id, expense_date, category, subcategory, description, supplier_name,
                    amount, currency, payment_method, reference_number, receipt_path, receipt_mime,
                    receipt_size_bytes, created_at, updated_at
             FROM expenses
             WHERE {$whereSql}
             ORDER BY expense_date DESC, id DESC
             LIMIT :limit OFFSET :offset"
        );
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue('limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue('offset', ($page - 1) * $perPage, PDO::PARAM_INT);
        $stmt->execute();

        $items = array_map([self::class, 'formatRow'], $stmt->fetchAll());

        return Response::ok($items, [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => max(1, (int) ceil($total / $perPage)),
            'summary' => [
                'total_expenses' => round((float) ($summary['total_expenses'] ?? 0), 2),
                'expense_count' => (int) ($summary['expense_count'] ?? 0),
                'cogs_parts_total' => round((float) ($summary['cogs_parts_total'] ?? 0), 2),
                'fuel_field_ops_total' => round((float) ($summary['fuel_field_ops_total'] ?? 0), 2),
                'overhead_total' => round((float) ($summary['overhead_total'] ?? 0), 2),
            ],
        ]);
    }

    /** GET /v1/expenses/{id} */
    public function show(Request $request): Response
    {
        $businessId = Guard::businessId($request);
        $id = self::routeId($request->params['id'] ?? '');
        return Response::ok(self::formatRow($this->findOrFail($businessId, $id)));
    }

    /** POST /v1/expenses */
    public function store(Request $request): Response
    {
        $ctx = Guard::auth($request);
        $businessId = Guard::businessId($request);
        $body = $request->json();
        $in = new Input($body);

        $expenseDate = self::parseDate($body['expense_date'] ?? null, 'expense_date', true, $in);
        $category = $in->oneOf('category', self::CATEGORIES);
        $subcategory = $in->string('subcategory', false, 60);
        $description = $in->string('description', true, 255);
        $supplierName = $in->string('supplier_name', false, 150);
        $amount = self::parsePositiveMoney($body['amount'] ?? null, 'amount', $in);
        $paymentMethod = isset($body['payment_method']) && $body['payment_method'] !== null && $body['payment_method'] !== ''
            ? $in->oneOf('payment_method', self::PAYMENT_METHODS)
            : null;
        $referenceNumber = $in->string('reference_number', false, 100);
        $in->validate();

        $currStmt = $this->pdo->prepare('SELECT currency FROM businesses WHERE id = :id LIMIT 1');
        $currStmt->execute(['id' => $businessId]);
        $currency = (string) ($currStmt->fetchColumn() ?: 'PHP');

        $stmt = $this->pdo->prepare(
            'INSERT INTO expenses (
                business_id, expense_date, category, subcategory, description, supplier_name,
                amount, currency, payment_method, reference_number, created_by
             ) VALUES (
                :business_id, :expense_date, :category, :subcategory, :description, :supplier_name,
                :amount, :currency, :payment_method, :reference_number, :created_by
             )'
        );
        $stmt->execute([
            'business_id' => $businessId,
            'expense_date' => $expenseDate,
            'category' => $category,
            'subcategory' => $subcategory,
            'description' => $description,
            'supplier_name' => $supplierName,
            'amount' => $amount,
            'currency' => $currency,
            'payment_method' => $paymentMethod,
            'reference_number' => $referenceNumber,
            'created_by' => $ctx->userId,
        ]);
        $id = (int) $this->pdo->lastInsertId();

        $this->audit->log('expense.created', [
            'business_id' => $businessId,
            'user_id' => $ctx->userId,
            'entity_type' => 'expense',
            'entity_id' => $id,
            'new' => [
                'expense_date' => $expenseDate,
                'category' => $category,
                'description' => $description,
                'amount' => $amount,
                'supplier_name' => $supplierName,
            ],
            'ip' => $request->ip,
            'user_agent' => $request->userAgent(),
            'request_id' => $request->requestId,
        ]);

        return Response::ok(self::formatRow($this->findOrFail($businessId, $id)), null, 201);
    }

    /** PATCH /v1/expenses/{id} */
    public function update(Request $request): Response
    {
        $ctx = Guard::auth($request);
        $businessId = Guard::businessId($request);
        $id = self::routeId($request->params['id'] ?? '');
        $existing = $this->findOrFail($businessId, $id);

        $body = $request->json();
        $in = new Input($body);

        $expenseDate = array_key_exists('expense_date', $body)
            ? self::parseDate($body['expense_date'], 'expense_date', true, $in)
            : $existing['expense_date'];
        $category = array_key_exists('category', $body)
            ? $in->oneOf('category', self::CATEGORIES)
            : $existing['category'];
        $subcategory = array_key_exists('subcategory', $body)
            ? $in->string('subcategory', false, 60)
            : $existing['subcategory'];
        $description = array_key_exists('description', $body)
            ? $in->string('description', true, 255)
            : $existing['description'];
        $supplierName = array_key_exists('supplier_name', $body)
            ? $in->string('supplier_name', false, 150)
            : $existing['supplier_name'];
        $amount = array_key_exists('amount', $body)
            ? self::parsePositiveMoney($body['amount'], 'amount', $in)
            : round((float) $existing['amount'], 2);
        $paymentMethod = array_key_exists('payment_method', $body)
            ? (($body['payment_method'] === null || $body['payment_method'] === '') ? null : $in->oneOf('payment_method', self::PAYMENT_METHODS))
            : $existing['payment_method'];
        $referenceNumber = array_key_exists('reference_number', $body)
            ? $in->string('reference_number', false, 100)
            : $existing['reference_number'];
        $in->validate();

        $stmt = $this->pdo->prepare(
            'UPDATE expenses
             SET expense_date = :expense_date,
                 category = :category,
                 subcategory = :subcategory,
                 description = :description,
                 supplier_name = :supplier_name,
                 amount = :amount,
                 payment_method = :payment_method,
                 reference_number = :reference_number,
                 updated_by = :actor
             WHERE business_id = :business_id AND id = :id AND is_deleted = 0'
        );
        $stmt->execute([
            'expense_date' => $expenseDate,
            'category' => $category,
            'subcategory' => $subcategory,
            'description' => $description,
            'supplier_name' => $supplierName,
            'amount' => $amount,
            'payment_method' => $paymentMethod,
            'reference_number' => $referenceNumber,
            'actor' => $ctx->userId,
            'business_id' => $businessId,
            'id' => $id,
        ]);

        $this->audit->log('expense.updated', [
            'business_id' => $businessId,
            'user_id' => $ctx->userId,
            'entity_type' => 'expense',
            'entity_id' => $id,
            'old' => ['category' => $existing['category'], 'amount' => (float) $existing['amount']],
            'new' => ['category' => $category, 'amount' => $amount, 'description' => $description],
            'ip' => $request->ip,
            'user_agent' => $request->userAgent(),
            'request_id' => $request->requestId,
        ]);

        return Response::ok(self::formatRow($this->findOrFail($businessId, $id)));
    }

    /** DELETE /v1/expenses/{id} (soft delete, business_admin/super_admin only) */
    public function destroy(Request $request): Response
    {
        $ctx = Guard::auth($request);
        $businessId = Guard::businessId($request);
        $id = self::routeId($request->params['id'] ?? '');
        $existing = $this->findOrFail($businessId, $id);

        $this->pdo->prepare(
            'UPDATE expenses
             SET is_deleted = 1, deleted_at = NOW(), deleted_by = :actor, updated_by = :actor2
             WHERE business_id = :business_id AND id = :id AND is_deleted = 0'
        )->execute([
            'actor' => $ctx->userId,
            'actor2' => $ctx->userId,
            'business_id' => $businessId,
            'id' => $id,
        ]);

        $this->audit->log('expense.deleted', [
            'business_id' => $businessId,
            'user_id' => $ctx->userId,
            'entity_type' => 'expense',
            'entity_id' => $id,
            'old' => ['description' => $existing['description'], 'amount' => (float) $existing['amount']],
            'ip' => $request->ip,
            'user_agent' => $request->userAgent(),
            'request_id' => $request->requestId,
        ]);

        return Response::ok(['id' => $id, 'deleted' => true]);
    }

    /** POST /v1/expenses/{id}/receipt — multipart/form-data under field `receipt` (JPEG/PNG/WebP, <= 5MB). */
    public function uploadReceipt(Request $request): Response
    {
        $ctx = Guard::auth($request);
        $businessId = Guard::businessId($request);
        $id = self::routeId($request->params['id'] ?? '');
        $existing = $this->findOrFail($businessId, $id);

        $file = $request->files['receipt'] ?? null;
        if (!is_array($file) || !isset($file['tmp_name']) || !is_string($file['tmp_name'])) {
            throw HttpException::validation(['receipt' => 'Please attach a supplier receipt image (JPEG, PNG, or WebP).']);
        }
        $uploadError = (int) ($file['error'] ?? UPLOAD_ERR_OK);
        if ($uploadError !== UPLOAD_ERR_OK) {
            throw HttpException::validation(['receipt' => 'Receipt upload failed. Please try a smaller image file.']);
        }

        $tmpPath = $file['tmp_name'];
        if (!is_file($tmpPath) || !is_readable($tmpPath)) {
            throw HttpException::validation(['receipt' => 'Uploaded receipt file could not be read.']);
        }

        $size = (int) filesize($tmpPath);
        if ($size <= 0) {
            throw HttpException::validation(['receipt' => 'Uploaded receipt file is empty.']);
        }
        if ($size > $this->maxUploadBytes) {
            throw HttpException::validation(['receipt' => 'Receipt image must be 5 MB or smaller.']);
        }

        $mime = self::detectImageMime($tmpPath);
        if ($mime === null || !isset(self::ALLOWED_MIME_EXT[$mime])) {
            throw HttpException::validation(['receipt' => 'Only JPEG, PNG, and WebP receipt images are allowed.']);
        }
        $ext = self::ALLOWED_MIME_EXT[$mime];

        $tenantDir = rtrim($this->uploadRoot, '/\\') . DIRECTORY_SEPARATOR . $businessId;
        if (!is_dir($tenantDir) && !@mkdir($tenantDir, 0755, true) && !is_dir($tenantDir)) {
            throw new HttpException(500, 'storage_error', 'Unable to prepare upload directory.');
        }

        $filename = sprintf('receipt-%d-%s.%s', $id, bin2hex(random_bytes(8)), $ext);
        $destPath = $tenantDir . DIRECTORY_SEPARATOR . $filename;
        $moved = is_uploaded_file($tmpPath) ? @move_uploaded_file($tmpPath, $destPath) : @copy($tmpPath, $destPath);
        if (!$moved) {
            throw new HttpException(500, 'storage_error', 'Unable to save receipt image.');
        }

        $storedFilename = $filename;

        $this->pdo->prepare(
            'UPDATE expenses
             SET receipt_path = :path,
                 receipt_mime = :mime,
                 receipt_size_bytes = :size,
                 updated_by = :actor
             WHERE business_id = :business_id AND id = :id AND is_deleted = 0'
        )->execute([
            'path' => $storedFilename,
            'mime' => $mime,
            'size' => $size,
            'actor' => $ctx->userId,
            'business_id' => $businessId,
            'id' => $id,
        ]);

        $oldReceipt = is_string($existing['receipt_path'] ?? null) ? basename($existing['receipt_path']) : '';
        if ($oldReceipt !== '' && $oldReceipt !== $filename && preg_match('/^receipt-\d+-[a-f0-9]{8,40}\.(?:jpg|png|webp)$/', $oldReceipt) === 1) {
            $oldFullPath = $tenantDir . DIRECTORY_SEPARATOR . $oldReceipt;
            if (is_file($oldFullPath)) {
                @unlink($oldFullPath);
            }
        }

        $this->audit->log('expense.receipt.uploaded', [
            'business_id' => $businessId,
            'user_id' => $ctx->userId,
            'entity_type' => 'expense',
            'entity_id' => $id,
            'old' => ['receipt_path' => $existing['receipt_path']],
            'new' => ['receipt_path' => $storedFilename, 'receipt_mime' => $mime, 'receipt_size_bytes' => $size],
            'ip' => $request->ip,
            'user_agent' => $request->userAgent(),
            'request_id' => $request->requestId,
        ]);

        return Response::ok(self::formatRow($this->findOrFail($businessId, $id)));
    }

    /** GET /v1/expenses/{id}/receipt — authenticated, tenant-scoped supplier receipt download. */
    public function serveReceipt(Request $request): Response
    {
        $businessId = Guard::businessId($request);
        $id = self::routeId($request->params['id'] ?? '');
        $row = $this->findOrFail($businessId, $id);

        $rawPath = is_string($row['receipt_path'] ?? null) ? trim($row['receipt_path']) : '';
        if ($rawPath === '') {
            throw HttpException::notFound('Receipt not found.');
        }
        $basename = basename($rawPath);
        if (preg_match('/^receipt-[1-9]\d{0,18}-[a-f0-9]{16}\.(jpg|png|webp)$/', $basename) !== 1) {
            throw HttpException::notFound('Receipt not found.');
        }

        $diskPath = rtrim($this->uploadRoot, '/\\') . DIRECTORY_SEPARATOR . $businessId . DIRECTORY_SEPARATOR . $basename;
        if (!is_file($diskPath) || !is_readable($diskPath)) {
            throw HttpException::notFound('Receipt not found.');
        }

        $bytes = file_get_contents($diskPath);
        if ($bytes === false) {
            throw HttpException::notFound('Receipt not found.');
        }

        $mime = is_string($row['receipt_mime'] ?? null) && isset(self::ALLOWED_MIME_EXT[$row['receipt_mime']])
            ? $row['receipt_mime']
            : 'application/octet-stream';

        return Response::binary($bytes, $mime)->withHeader('Cache-Control', 'private, no-store');
    }

    /** @return array<string, mixed> */
    private function findOrFail(int $businessId, int $id): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, business_id, expense_date, category, subcategory, description, supplier_name,
                    amount, currency, payment_method, reference_number, receipt_path, receipt_mime,
                    receipt_size_bytes, created_at, updated_at
             FROM expenses
             WHERE business_id = :business_id AND id = :id AND is_deleted = 0
             LIMIT 1'
        );
        $stmt->execute(['business_id' => $businessId, 'id' => $id]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw HttpException::notFound('Expense record not found.');
        }
        return $row;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    public static function formatRow(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'business_id' => (int) $row['business_id'],
            'expense_date' => $row['expense_date'],
            'category' => $row['category'],
            'subcategory' => $row['subcategory'],
            'description' => $row['description'],
            'supplier_name' => $row['supplier_name'],
            'amount' => round((float) $row['amount'], 2),
            'currency' => $row['currency'],
            'payment_method' => $row['payment_method'],
            'reference_number' => $row['reference_number'],
            'receipt_path' => ($row['receipt_path'] !== null && $row['receipt_path'] !== '') ? '/v1/expenses/' . (int) $row['id'] . '/receipt' : null,
            'receipt_mime' => $row['receipt_mime'],
            'receipt_size_bytes' => $row['receipt_size_bytes'] === null ? null : (int) $row['receipt_size_bytes'],
            'created_at' => Time::iso($row['created_at'] ?? null),
            'updated_at' => Time::iso($row['updated_at'] ?? null),
        ];
    }

    private static function detectImageMime(string $path): ?string
    {
        $head = @file_get_contents($path, false, null, 0, 16);
        if (!is_string($head) || strlen($head) < 12) {
            return null;
        }
        if (str_starts_with($head, "\xFF\xD8\xFF")) {
            return 'image/jpeg';
        }
        if (str_starts_with($head, "\x89PNG\r\n\x1A\n")) {
            return 'image/png';
        }
        if (substr($head, 0, 4) === 'RIFF' && substr($head, 8, 4) === 'WEBP') {
            return 'image/webp';
        }
        return null;
    }

    private static function parsePositiveMoney(mixed $raw, string $field, Input $in): ?float
    {
        if ($raw === null || $raw === '') {
            $in->addError($field, 'Amount is required.');
            return null;
        }
        if (is_int($raw) || is_float($raw)) {
            $val = (float) $raw;
        } elseif (is_string($raw) && is_numeric(trim($raw))) {
            $val = (float) trim($raw);
        } else {
            $in->addError($field, 'Enter a valid positive amount.');
            return null;
        }
        if (!is_finite($val) || $val <= 0 || $val > 99_999_999.99) {
            $in->addError($field, 'Amount must be greater than 0.');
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

    private static function routeId(string $raw): int
    {
        if (preg_match('/^[1-9]\d{0,18}$/', $raw) !== 1) {
            throw HttpException::notFound('Expense record not found.');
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
