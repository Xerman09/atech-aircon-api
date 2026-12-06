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
use App\Support\StorefrontSettings;
use App\Support\Time;
use DateTimeZone;
use finfo;
use PDO;

final class BusinessController
{
    private const ALLOWED_CURRENCIES = ['PHP', 'USD', 'SGD', 'EUR'];
    private const ALLOWED_LOGO_MIMES = [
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

    /** GET /v1/business — the tenant in scope (own business, or X-Business-Id for super admins). */
    public function current(Request $request): Response
    {
        return Response::ok($this->fetchBusiness(Guard::businessId($request)));
    }

    /** PATCH /v1/business/storefront — updates storefront branding, contacts, coverage areas, catalog, and service rates. */
    public function updateStorefront(Request $request): Response
    {
        $ctx = Guard::auth($request);
        $businessId = Guard::businessId($request);
        $existing = $this->fetchRawBusiness($businessId);
        $body = $request->json();
        $in = new Input($body);

        $name = array_key_exists('name', $body) ? $in->string('name', true, 150, 2) : (string) $existing['name'];
        $phone = array_key_exists('phone', $body) ? $in->phone('phone', false) : $existing['phone'];
        $email = array_key_exists('email', $body) ? $in->email('email', false) : $existing['email'];
        $addressLine = array_key_exists('address_line', $body) ? $in->string('address_line', false, 255) : $existing['address_line'];
        $barangay = array_key_exists('barangay', $body) ? $in->string('barangay', false, 100) : $existing['barangay'];
        $city = array_key_exists('city', $body) ? $in->string('city', false, 100) : $existing['city'];
        $province = array_key_exists('province', $body) ? $in->string('province', false, 100) : $existing['province'];
        $postalCode = array_key_exists('postal_code', $body) ? $in->string('postal_code', false, 10) : $existing['postal_code'];

        $primaryColor = array_key_exists('primary_color', $body)
            ? self::validateHexColor($body['primary_color'], 'primary_color', $in)
            : $existing['primary_color'];
        $accentColor = array_key_exists('accent_color', $body)
            ? self::validateHexColor($body['accent_color'], 'accent_color', $in)
            : $existing['accent_color'];

        // Brand colours are part of the Brand Customizer module; contact details and catalog stay editable on every plan.
        $colorsChanged = $primaryColor !== $existing['primary_color'] || $accentColor !== $existing['accent_color'];
        if ($colorsChanged && !$ctx->isSuperAdmin()) {
            $modules = PlanCatalog::modulesForBusiness($this->pdo, $businessId);
            if (($modules['brand_customizer'] ?? false) !== true) {
                throw new HttpException(403, 'module_not_in_plan', 'Custom brand colours are not included in your current plan. Upgrade your plan to use them.', ['module' => 'brand_customizer']);
            }
        }

        $timezone = (string) $existing['timezone'];
        if (array_key_exists('timezone', $body)) {
            $tz = $in->string('timezone', true, 64);
            if ($tz !== null && !in_array($tz, DateTimeZone::listIdentifiers(), true)) {
                $in->addError('timezone', 'Choose a valid IANA timezone, e.g. Asia/Manila.');
            } elseif ($tz !== null) {
                $timezone = $tz;
            }
        }

        $currency = (string) $existing['currency'];
        if (array_key_exists('currency', $body)) {
            $cur = $in->oneOf('currency', self::ALLOWED_CURRENCIES);
            if ($cur !== null) {
                $currency = $cur;
            }
        }

        $currentSettings = StorefrontSettings::fromJson(is_string($existing['settings'] ?? null) ? $existing['settings'] : null);
        $nextSettings = StorefrontSettings::validatePayload($body, $in, $currentSettings);

        $in->validate();

        $stmt = $this->pdo->prepare(
            'UPDATE businesses
             SET name = :name,
                 phone = :phone,
                 email = :email,
                 address_line = :address_line,
                 barangay = :barangay,
                 city = :city,
                 province = :province,
                 postal_code = :postal_code,
                 primary_color = :primary_color,
                 accent_color = :accent_color,
                 timezone = :timezone,
                 currency = :currency,
                 settings = :settings,
                 updated_by = :actor
             WHERE id = :id AND is_deleted = 0'
        );
        $stmt->execute([
            'name' => $name,
            'phone' => $phone,
            'email' => $email,
            'address_line' => $addressLine,
            'barangay' => $barangay,
            'city' => $city,
            'province' => $province,
            'postal_code' => $postalCode,
            'primary_color' => $primaryColor,
            'accent_color' => $accentColor,
            'timezone' => $timezone,
            'currency' => $currency,
            'settings' => json_encode($nextSettings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'actor' => $ctx->userId,
            'id' => $businessId,
        ]);

        $this->audit->log('business.storefront.updated', [
            'business_id' => $businessId,
            'user_id' => $ctx->userId,
            'entity_type' => 'business',
            'entity_id' => $businessId,
            'old' => [
                'name' => $existing['name'],
                'primary_color' => $existing['primary_color'],
                'accent_color' => $existing['accent_color'],
                'timezone' => $existing['timezone'],
                'currency' => $existing['currency'],
            ],
            'new' => [
                'name' => $name,
                'primary_color' => $primaryColor,
                'accent_color' => $accentColor,
                'timezone' => $timezone,
                'currency' => $currency,
                'coverage_areas_count' => count($nextSettings['coverage_areas']),
                'service_rates_count' => count($nextSettings['service_rates']),
                'ac_catalog_count' => count($nextSettings['ac_catalog']),
            ],
            'ip' => $request->ip,
            'user_agent' => $request->userAgent(),
            'request_id' => $request->requestId,
        ]);

        return Response::ok($this->fetchBusiness($businessId));
    }

    /** POST /v1/business/logo — multipart/form-data file upload under field `logo` (JPEG/PNG/WebP, <= 5MB). */
    public function uploadLogo(Request $request): Response
    {
        $ctx = Guard::auth($request);
        $businessId = Guard::businessId($request);
        $existing = $this->fetchRawBusiness($businessId);

        $file = $request->files['logo'] ?? null;
        if (!is_array($file) || !isset($file['tmp_name']) || !is_string($file['tmp_name'])) {
            throw HttpException::validation(['logo' => 'Please attach a logo image file (JPEG, PNG, or WebP).']);
        }
        $uploadError = (int) ($file['error'] ?? UPLOAD_ERR_OK);
        if ($uploadError !== UPLOAD_ERR_OK) {
            throw HttpException::validation(['logo' => 'Upload failed. Please try a smaller image file.']);
        }

        $tmpPath = $file['tmp_name'];
        if (!is_file($tmpPath) || !is_readable($tmpPath)) {
            throw HttpException::validation(['logo' => 'Uploaded file could not be read.']);
        }

        $size = (int) filesize($tmpPath);
        if ($size <= 0 || $size > $this->maxUploadBytes) {
            $maxMb = (int) round($this->maxUploadBytes / 1_048_576);
            throw HttpException::validation(['logo' => "Logo must be smaller than {$maxMb}MB."]);
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = (string) $finfo->file($tmpPath);
        if (!isset(self::ALLOWED_LOGO_MIMES[$mime])) {
            throw HttpException::validation(['logo' => 'Only JPEG, PNG, and WebP images are allowed.']);
        }
        $ext = self::ALLOWED_LOGO_MIMES[$mime];

        $tenantDir = rtrim($this->uploadRoot, '/\\') . DIRECTORY_SEPARATOR . $businessId;
        if (!is_dir($tenantDir) && !@mkdir($tenantDir, 0755, true) && !is_dir($tenantDir)) {
            throw new HttpException(500, 'upload_storage_error', 'Unable to prepare upload directory.');
        }

        $filename = 'logo-' . bin2hex(random_bytes(10)) . '.' . $ext;
        $targetPath = $tenantDir . DIRECTORY_SEPARATOR . $filename;
        $bytes = file_get_contents($tmpPath);
        if ($bytes === false || file_put_contents($targetPath, $bytes) === false) {
            throw new HttpException(500, 'upload_storage_error', 'Unable to save logo file.');
        }

        $publicPath = "/v1/public/uploads/{$businessId}/{$filename}";

        $this->pdo->prepare('UPDATE businesses SET logo_path = :logo, updated_by = :actor WHERE id = :id AND is_deleted = 0')
            ->execute(['logo' => $publicPath, 'actor' => $ctx->userId, 'id' => $businessId]);

        $oldLogo = is_string($existing['logo_path'] ?? null) ? basename($existing['logo_path']) : '';
        if ($oldLogo !== '' && $oldLogo !== $filename && preg_match('/^logo-[a-f0-9]{12,40}\.(?:jpg|png|webp)$/', $oldLogo) === 1) {
            $oldFullPath = $tenantDir . DIRECTORY_SEPARATOR . $oldLogo;
            if (is_file($oldFullPath)) {
                @unlink($oldFullPath);
            }
        }

        $this->audit->log('business.logo.updated', [
            'business_id' => $businessId,
            'user_id' => $ctx->userId,
            'entity_type' => 'business',
            'entity_id' => $businessId,
            'old' => ['logo_path' => $existing['logo_path']],
            'new' => ['logo_path' => $publicPath, 'mime' => $mime, 'bytes' => $size],
            'ip' => $request->ip,
            'user_agent' => $request->userAgent(),
            'request_id' => $request->requestId,
        ]);

        return Response::ok(['logo_path' => $publicPath]);
    }

    /** GET /v1/public/uploads/{business_id}/{name}.{ext} — safely serves uploaded tenant assets. */
    public function serveUpload(Request $request): Response
    {
        $bizRaw = $request->params['business_id'] ?? '';
        $name = $request->params['name'] ?? '';
        $ext = strtolower($request->params['ext'] ?? '');

        if (preg_match('/^[1-9]\d{0,18}$/', $bizRaw) !== 1 || preg_match('/^logo-[a-f0-9]{12,40}$/', $name) !== 1) {
            throw HttpException::notFound('File not found.');
        }

        $mimeByExt = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
        if (!isset($mimeByExt[$ext])) {
            throw HttpException::notFound('File not found.');
        }

        $path = rtrim($this->uploadRoot, '/\\') . DIRECTORY_SEPARATOR . $bizRaw . DIRECTORY_SEPARATOR . "{$name}.{$ext}";
        if (!is_file($path) || !is_readable($path)) {
            throw HttpException::notFound('File not found.');
        }

        $bytes = file_get_contents($path);
        if ($bytes === false) {
            throw HttpException::notFound('File not found.');
        }

        return Response::binary($bytes, $mimeByExt[$ext]);
    }

    /** @return array<string, mixed> */
    private function fetchRawBusiness(int $businessId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, slug, name, legal_name, status, subscription_plan, subscription_status, subscription_expires_at,
                    email, phone, address_line, barangay, city, province, postal_code, logo_path, primary_color,
                    accent_color, timezone, currency, settings, created_at
             FROM businesses WHERE id = :business_id AND is_deleted = 0'
        );
        $stmt->execute(['business_id' => $businessId]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw HttpException::notFound('Business not found.');
        }
        return $row;
    }

    /** @return array<string, mixed> */
    private function fetchBusiness(int $businessId): array
    {
        $row = $this->fetchRawBusiness($businessId);
        $storefront = StorefrontSettings::fromJson(is_string($row['settings'] ?? null) ? $row['settings'] : null);
        unset($row['settings']);

        $row['id'] = (int) $row['id'];
        $row['subscription_expires_at'] = Time::iso($row['subscription_expires_at']);
        $row['created_at'] = Time::iso($row['created_at']);
        $row['tagline'] = $storefront['tagline'];
        $row['about'] = $storefront['about'];
        $row['business_hours'] = $storefront['business_hours'];
        $row['coverage_areas'] = $storefront['coverage_areas'];
        $row['service_rates'] = $storefront['service_rates'];
        $row['ac_catalog'] = $storefront['ac_catalog'];
        $row['modules'] = PlanCatalog::modulesForBusiness($this->pdo, $businessId);
        return $row;
    }

    private static function validateHexColor(mixed $value, string $field, Input $in): ?string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }
        if (!is_string($value)) {
            $in->addError($field, 'Color must be a 6-digit hex code like #0F294A.');
            return null;
        }
        $trimmed = strtoupper(trim($value));
        if (preg_match('/^#[0-9A-F]{6}$/', $trimmed) !== 1) {
            $in->addError($field, 'Color must be a 6-digit hex code like #0F294A.');
            return null;
        }
        return $trimmed;
    }
}
