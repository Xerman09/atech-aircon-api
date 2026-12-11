<?php
declare(strict_types=1);

namespace App\Registration;

use App\Audit\AuditLogger;
use App\Auth\PasswordHasher;
use App\Http\HttpException;
use App\Http\Request;
use PDO;
use PDOException;
use Throwable;

/**
 * Creates a tenant workspace: one `businesses` row (status pending until a super admin approves it in Phase 6)
 * and its first `business_admin` user, atomically. Pending businesses can sign in and set up, but stay out of
 * the public directory.
 */
final class RegistrationService
{
    public const TERMS_VERSION = '2026-11-30';

    public function __construct(private readonly PDO $pdo, private readonly AuditLogger $audit)
    {
    }

    public function isSlugTaken(string $slug): bool
    {
        // Soft-deleted businesses keep their slug reserved so old links never point at a new owner.
        $stmt = $this->pdo->prepare('SELECT 1 FROM businesses WHERE slug = :slug LIMIT 1');
        $stmt->execute(['slug' => $slug]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * @param array{business_name: string, slug: string, owner_name: string, owner_first_name?: ?string, owner_middle_name?: ?string, owner_last_name?: ?string, owner_suffix?: ?string, email: string, phone: string, password: string, city: string, barangay: ?string, address_line?: ?string, province?: ?string, postal_code?: ?string, plan: string} $data
     * @param ?array{tmp_name: string, ext: string, mime: string, size: int} $logo
     * @return array{business: array{id: int, slug: string, name: string, status: string, plan: string, logo_path: ?string}, owner: array{id: int, email: string}}
     */
    public function register(array $data, Request $request, ?array $logo = null, string $uploadRoot = ''): array
    {
        $hash = PasswordHasher::hash($data['password']);
        $savedFile = null;
        $logoPath = null;

        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare(
                "INSERT INTO businesses (slug, name, status, subscription_plan, subscription_status, email, phone, address_line, barangay, city, province, postal_code)
                 VALUES (:slug, :name, 'pending', :plan, 'trialing', :email, :phone, :address_line, :barangay, :city, :province, :postal_code)"
            )->execute([
                'slug' => $data['slug'], 'name' => $data['business_name'], 'plan' => $data['plan'], 'email' => $data['email'],
                'phone' => $data['phone'], 'barangay' => $data['barangay'], 'city' => $data['city'],
                'address_line' => $data['address_line'] ?? null, 'province' => $data['province'] ?? null, 'postal_code' => $data['postal_code'] ?? null,
            ]);
            $businessId = (int) $this->pdo->lastInsertId();

            if ($logo !== null && $uploadRoot !== '') {
                $tenantDir = rtrim($uploadRoot, '/\\') . DIRECTORY_SEPARATOR . $businessId;
                if (!is_dir($tenantDir) && !@mkdir($tenantDir, 0755, true) && !is_dir($tenantDir)) {
                    throw new HttpException(500, 'upload_storage_error', 'Unable to prepare upload directory.');
                }
                $filename = 'logo-' . bin2hex(random_bytes(10)) . '.' . $logo['ext'];
                $targetPath = $tenantDir . DIRECTORY_SEPARATOR . $filename;
                $bytes = file_get_contents($logo['tmp_name']);
                if ($bytes === false || file_put_contents($targetPath, $bytes) === false) {
                    throw new HttpException(500, 'upload_storage_error', 'Unable to save business logo.');
                }
                $savedFile = $targetPath;
                $logoPath = "/v1/public/uploads/{$businessId}/{$filename}";
            }

            $this->pdo->prepare(
                "INSERT INTO users (business_id, role, full_name, first_name, middle_name, last_name, name_suffix, email, phone, password_hash, password_changed_at, terms_version, terms_accepted_at, terms_accepted_ip)
                 VALUES (:b, 'business_admin', :name, :first, :middle, :last, :suffix, :email, :phone, :hash, NOW(), :tv, NOW(), :ip)"
            )->execute([
                'b' => $businessId, 'name' => $data['owner_name'],
                'first' => $data['owner_first_name'] ?? null, 'middle' => $data['owner_middle_name'] ?? null, 'last' => $data['owner_last_name'] ?? null, 'suffix' => $data['owner_suffix'] ?? null,
                'email' => $data['email'], 'phone' => $data['phone'],
                'hash' => $hash, 'tv' => self::TERMS_VERSION, 'ip' => $request->ip,
            ]);
            $userId = (int) $this->pdo->lastInsertId();

            $this->pdo->prepare('UPDATE businesses SET logo_path = :logo, created_by = :u, updated_by = :u2 WHERE id = :b')
                ->execute(['logo' => $logoPath, 'u' => $userId, 'u2' => $userId, 'b' => $businessId]);
            $this->pdo->prepare('UPDATE users SET created_by = :u, updated_by = :u2 WHERE id = :u3 AND business_id = :b')->execute(['u' => $userId, 'u2' => $userId, 'u3' => $userId, 'b' => $businessId]);

            $this->audit->log('business.registered', [
                'business_id' => $businessId, 'user_id' => $userId, 'entity_type' => 'business', 'entity_id' => $businessId,
                'new' => ['slug' => $data['slug'], 'plan' => $data['plan'], 'terms_version' => self::TERMS_VERSION, 'logo_path' => $logoPath],
                'ip' => $request->ip, 'user_agent' => $request->userAgent(), 'request_id' => $request->requestId,
            ]);
            $this->pdo->commit();
        } catch (PDOException $e) {
            if ($savedFile !== null && is_file($savedFile)) {
                @unlink($savedFile);
            }
            $this->rollBack();
            // 23000 = integrity constraint violation: the slug was claimed between the check and the insert.
            if ($e->getCode() === '23000' && str_contains($e->getMessage(), 'uq_businesses_slug')) {
                throw new HttpException(409, 'slug_taken', 'That page address was just taken. Please choose another.', ['fields' => ['slug' => 'This address is already taken.']]);
            }
            throw $e;
        } catch (Throwable $e) {
            if ($savedFile !== null && is_file($savedFile)) {
                @unlink($savedFile);
            }
            $this->rollBack();
            throw $e;
        }

        return [
            'business' => ['id' => $businessId, 'slug' => $data['slug'], 'name' => $data['business_name'], 'status' => 'pending', 'plan' => $data['plan'], 'logo_path' => $logoPath],
            'owner' => ['id' => $userId, 'email' => $data['email']],
        ];
    }

    private function rollBack(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }
}
