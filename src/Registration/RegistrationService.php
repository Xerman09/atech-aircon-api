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
     * @param array{business_name: string, slug: string, owner_name: string, email: string, phone: string, password: string, city: string, barangay: ?string, plan: string} $data
     * @return array{business: array{id: int, slug: string, name: string, status: string, plan: string}, owner: array{id: int, email: string}}
     */
    public function register(array $data, Request $request): array
    {
        $hash = PasswordHasher::hash($data['password']);
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare(
                "INSERT INTO businesses (slug, name, status, subscription_plan, subscription_status, email, phone, barangay, city)
                 VALUES (:slug, :name, 'pending', :plan, 'trialing', :email, :phone, :barangay, :city)"
            )->execute([
                'slug' => $data['slug'], 'name' => $data['business_name'], 'plan' => $data['plan'], 'email' => $data['email'],
                'phone' => $data['phone'], 'barangay' => $data['barangay'], 'city' => $data['city'],
            ]);
            $businessId = (int) $this->pdo->lastInsertId();

            $this->pdo->prepare(
                "INSERT INTO users (business_id, role, full_name, email, phone, password_hash, password_changed_at, terms_version, terms_accepted_at, terms_accepted_ip)
                 VALUES (:b, 'business_admin', :name, :email, :phone, :hash, NOW(), :tv, NOW(), :ip)"
            )->execute([
                'b' => $businessId, 'name' => $data['owner_name'], 'email' => $data['email'], 'phone' => $data['phone'],
                'hash' => $hash, 'tv' => self::TERMS_VERSION, 'ip' => $request->ip,
            ]);
            $userId = (int) $this->pdo->lastInsertId();

            $this->pdo->prepare('UPDATE businesses SET created_by = :u, updated_by = :u2 WHERE id = :b')->execute(['u' => $userId, 'u2' => $userId, 'b' => $businessId]);
            $this->pdo->prepare('UPDATE users SET created_by = :u, updated_by = :u2 WHERE id = :u3 AND business_id = :b')->execute(['u' => $userId, 'u2' => $userId, 'u3' => $userId, 'b' => $businessId]);

            $this->audit->log('business.registered', [
                'business_id' => $businessId, 'user_id' => $userId, 'entity_type' => 'business', 'entity_id' => $businessId,
                'new' => ['slug' => $data['slug'], 'plan' => $data['plan'], 'terms_version' => self::TERMS_VERSION],
                'ip' => $request->ip, 'user_agent' => $request->userAgent(), 'request_id' => $request->requestId,
            ]);
            $this->pdo->commit();
        } catch (PDOException $e) {
            $this->rollBack();
            // 23000 = integrity constraint violation: the slug was claimed between the check and the insert.
            if ($e->getCode() === '23000' && str_contains($e->getMessage(), 'uq_businesses_slug')) {
                throw new HttpException(409, 'slug_taken', 'That page address was just taken. Please choose another.', ['fields' => ['slug' => 'This address is already taken.']]);
            }
            throw $e;
        } catch (Throwable $e) {
            $this->rollBack();
            throw $e;
        }

        return [
            'business' => ['id' => $businessId, 'slug' => $data['slug'], 'name' => $data['business_name'], 'status' => 'pending', 'plan' => $data['plan']],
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
