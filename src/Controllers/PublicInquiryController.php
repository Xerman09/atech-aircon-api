<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Audit\AuditLogger;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Security\BotVerifier;
use App\Security\RateLimiter;
use App\Support\Input;
use App\Support\Time;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Public storefront inquiry/booking endpoint.
 * Enforces RA 10173 explicit opt-in consent, per-IP rate limiting, optional Turnstile bot check,
 * and strict tenant resolution by slug (never trusting client-supplied business_id or status).
 */
final class PublicInquiryController
{
    public const CONSENT_VERSION = 'RA10173-2026-01';
    public const SERVICE_TYPES = [
        'installation',
        'cleaning',
        'repair',
        'pms',
        'freon_charging',
        'inspection',
        'unit_purchase',
        'other',
    ];

    public function __construct(
        private readonly PDO $pdo,
        private readonly AuditLogger $audit,
        private readonly RateLimiter $limiter,
        private readonly BotVerifier $bot,
        private readonly bool $requireBot = false,
        private readonly int $rateLimitPerHour = 20,
    ) {
    }

    /** POST /v1/public/businesses/{slug}/inquiries */
    public function store(Request $request): Response
    {
        $this->limiter->hit('inquiry:' . $request->ip, $this->rateLimitPerHour, 3600);

        $slug = (string) ($request->params['slug'] ?? '');
        $bizStmt = $this->pdo->prepare(
            "SELECT id, slug, name FROM businesses
             WHERE slug = :slug AND is_deleted = 0 AND status IN ('active', 'pending')
             LIMIT 1"
        );
        $bizStmt->execute(['slug' => $slug]);
        $business = $bizStmt->fetch();
        if ($business === false) {
            throw HttpException::notFound('Business not found.');
        }
        $businessId = (int) $business['id'];

        $body = $request->json();
        $in = new Input($body);

        $fullName = $in->string('full_name', true, 150, 2);
        $phone = $in->phone('phone', true);
        $email = $in->email('email', false);
        $addressLine = $in->string('address_line', false, 255);
        $barangay = $in->string('barangay', false, 100);
        $city = $in->string('city', false, 100);
        $serviceType = $in->oneOf('service_type', self::SERVICE_TYPES, 'other');
        $message = $in->string('message', false, 2000);
        $in->accepted(
            'consent_given',
            'Please confirm your consent under the Data Privacy Act (RA 10173) so the business can contact you.',
        );

        $preferredDate = null;
        if (isset($body['preferred_date']) && $body['preferred_date'] !== '' && $body['preferred_date'] !== null) {
            $rawDate = is_string($body['preferred_date']) ? trim($body['preferred_date']) : '';
            $tz = new DateTimeZone('Asia/Manila');
            $parsed = preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawDate) === 1
                ? DateTimeImmutable::createFromFormat('!Y-m-d', $rawDate, $tz)
                : false;
            $today = (new DateTimeImmutable('today', $tz))->format('Y-m-d');
            if ($parsed === false || $parsed->format('Y-m-d') !== $rawDate) {
                $in->addError('preferred_date', 'Enter a valid date in YYYY-MM-DD format.');
            } elseif ($rawDate < $today) {
                $in->addError('preferred_date', 'Preferred date cannot be in the past.');
            } else {
                $preferredDate = $rawDate;
            }
        }

        $in->validate();

        // Fail closed in production if Turnstile is not configured; verify whenever enabled
        if ($this->requireBot && !$this->bot->enabled()) {
            throw new HttpException(503, 'service_unavailable', 'Security verification is temporarily unavailable.');
        }
        if ($this->bot->enabled()) {
            $token = is_string($body['bot_token'] ?? null) ? trim($body['bot_token']) : '';
            if (!$this->bot->verify($token, $request->ip)) {
                throw new HttpException(400, 'bot_check_failed', 'Security verification failed. Please try again.');
            }
        }

        $stmt = $this->pdo->prepare(
            "INSERT INTO inquiries (
                business_id, full_name, phone, email, address_line, barangay, city,
                service_type, preferred_date, message, status,
                consent_given, consent_version, consent_at, consent_ip, source
             ) VALUES (
                :business_id, :full_name, :phone, :email, :address_line, :barangay, :city,
                :service_type, :preferred_date, :message, 'new',
                1, :consent_version, NOW(), :consent_ip, 'web'
             )"
        );
        $stmt->execute([
            'business_id' => $businessId,
            'full_name' => $fullName,
            'phone' => $phone,
            'email' => $email,
            'address_line' => $addressLine,
            'barangay' => $barangay,
            'city' => $city,
            'service_type' => $serviceType,
            'preferred_date' => $preferredDate,
            'message' => $message,
            'consent_version' => self::CONSENT_VERSION,
            'consent_ip' => $request->ip,
        ]);

        $inquiryId = (int) $this->pdo->lastInsertId();
        $createdAt = $this->pdo->query("SELECT created_at FROM inquiries WHERE id = {$inquiryId}")->fetchColumn();

        $this->audit->log('inquiry.submitted', [
            'business_id' => $businessId,
            'user_id' => null,
            'entity_type' => 'inquiry',
            'entity_id' => $inquiryId,
            'new' => [
                'service_type' => $serviceType,
                'preferred_date' => $preferredDate,
                'consent_version' => self::CONSENT_VERSION,
                'source' => 'web',
            ],
            'ip' => $request->ip,
            'user_agent' => $request->userAgent(),
            'request_id' => $request->requestId,
        ]);

        return Response::ok([
            'id' => $inquiryId,
            'business_slug' => $business['slug'],
            'service_type' => $serviceType,
            'preferred_date' => $preferredDate,
            'status' => 'new',
            'created_at' => Time::iso(is_string($createdAt) ? $createdAt : null),
        ], null, 201);
    }
}
