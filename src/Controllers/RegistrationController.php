<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Auth\PasswordHasher;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Registration\RegistrationService;
use App\Registration\SlugPolicy;
use App\Security\BotVerifier;
use App\Security\RateLimiter;
use App\Support\Input;
use App\Support\PhAddress;
use App\Support\PhProvinces;
use finfo;

final class RegistrationController
{
    public const REGISTER_MAX_PER_HOUR = 5;
    public const SLUG_CHECKS_PER_MINUTE = 60;
    public const PLANS = ['free', 'starter', 'pro', 'enterprise'];
    public const NAME_SUFFIXES = ['Jr.', 'Sr.', 'II', 'III', 'IV', 'V'];
    /** Letters (any script, with accents), then letters, spaces, periods, apostrophes or hyphens. */
    private const NAME_PATTERN = "/^\\p{L}[\\p{L}\\p{M} .'\\x{2019}-]*$/u";
    private const ALLOWED_LOGO_MIMES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    public function __construct(
        private readonly RegistrationService $service,
        private readonly RateLimiter $limiter,
        private readonly BotVerifier $bot,
        private readonly bool $requireBot = false,
        private readonly int $registerPerHour = self::REGISTER_MAX_PER_HOUR,
        private readonly string $uploadRoot = '',
        private readonly int $maxUploadBytes = 5_242_880,
    ) {
    }

    /** GET /v1/public/slugs/{slug} — live availability for the registration form. */
    public function checkSlug(Request $request): Response
    {
        $this->limiter->hit('slug-check:' . $request->ip, self::SLUG_CHECKS_PER_MINUTE, 60);
        $slug = $request->params['slug'] ?? '';
        $error = SlugPolicy::formatError($slug);
        if ($error === null && $this->service->isSlugTaken($slug)) {
            $error = 'This address is already taken.';
        }
        return Response::ok(['slug' => $slug, 'available' => $error === null, 'reason' => $error]);
    }

    /**
     * POST /v1/public/register
     * Accepts application/json or multipart/form-data (with optional `logo` image upload <= 5MB).
     */
    public function register(Request $request): Response
    {
        if ($this->requireBot && !$this->bot->enabled()) {
            throw new HttpException(503, 'registration_unavailable', 'Registration is temporarily unavailable. Please try again later.');
        }
        $this->limiter->hit('register:' . $request->ip, $this->registerPerHour, 3600);
        $isMultipart = $request->post !== [] || str_contains(strtolower((string) $request->header('content-type')), 'multipart/form-data');
        $body = $request->formOrJson();
        if ($isMultipart && array_key_exists('accept_terms', $body)) {
            if ($body['accept_terms'] === 'true' || $body['accept_terms'] === '1') {
                $body['accept_terms'] = true;
            }
        }
        $in = new Input($body);
        $data = [
            'business_name' => $in->string('business_name', true, 150, 2),
            'slug' => $in->string('slug', true, SlugPolicy::MAX),
            'owner_name' => null,
            'owner_first_name' => null,
            'owner_middle_name' => null,
            'owner_last_name' => null,
            'owner_suffix' => null,
            'email' => $in->email('email'),
            'phone' => $in->phone('phone'),
            'password' => $in->password('password', 1, 256),
            'city' => $in->string('city', true, 100),
            'barangay' => $in->string('barangay', false, 100),
            'address_line' => $in->string('address_line', false, 255),
            'province' => $in->string('province', false, 100),
            'postal_code' => $in->string('postal_code', false, 10),
            'plan' => $in->oneOf('plan', self::PLANS, 'free'),
        ];
        // The sign-up form sends the owner's name in parts; older clients send owner_name.
        if (array_key_exists('owner_first_name', $body) || array_key_exists('owner_last_name', $body)) {
            $parts = [
                'owner_first_name' => $in->string('owner_first_name', true, 60),
                'owner_middle_name' => $in->string('owner_middle_name', false, 60),
                'owner_last_name' => $in->string('owner_last_name', true, 60),
            ];
            foreach ($parts as $field => $value) {
                if ($value !== null && preg_match(self::NAME_PATTERN, $value) !== 1) {
                    $in->addError($field, 'Use letters, spaces, hyphens, apostrophes and periods only.');
                }
            }
            $suffix = $body['owner_suffix'] ?? null;
            if ($suffix !== null && $suffix !== '' && (!is_string($suffix) || !in_array($suffix, self::NAME_SUFFIXES, true))) {
                $in->addError('owner_suffix', 'Choose a suffix from the list.');
                $suffix = null;
            }
            $data = [...$data, ...$parts, 'owner_suffix' => is_string($suffix) && $suffix !== '' ? $suffix : null];
            $data['owner_name'] = implode(' ', array_filter([$parts['owner_first_name'], $parts['owner_middle_name'], $parts['owner_last_name'], $data['owner_suffix']], static fn (?string $v): bool => $v !== null));
        } else {
            $data['owner_name'] = $in->string('owner_name', true, 150, 2);
        }

        // With a province, the city must be in it and the barangay in that city (PSGC lists). Older clients
        // that send no province keep the free-text city and barangay.
        if ($data['province'] !== null) {
            if (PhProvinces::canonical($data['province']) === null) {
                $in->addError('province', 'Choose a province from the list.');
            } elseif ($data['city'] !== null) {
                $place = PhAddress::check($data['province'], $data['city'], $data['barangay']);
                foreach ($place['errors'] as $field => $message) {
                    $in->addError($field, $message);
                }
                $data['province'] = $place['province'] ?? $data['province'];
                $data['city'] = $place['city'] ?? $data['city'];
                $data['barangay'] = $place['barangay'] ?? $data['barangay'];
            }
        }
        if ($data['postal_code'] !== null && preg_match('/^\d{4}$/', $data['postal_code']) !== 1) {
            $in->addError('postal_code', 'Enter the 4-digit postal code.');
        }
        $in->accepted('accept_terms', 'Please accept the Terms of Service and Privacy Policy.');
        if ($data['slug'] !== null && ($err = SlugPolicy::formatError($data['slug'])) !== null) {
            $in->addError('slug', $err);
        }
        if ($data['password'] !== null && ($err = PasswordHasher::policyError($data['password'], [$data['owner_first_name'], $data['owner_middle_name'], $data['owner_last_name'], $data['owner_name'], $data['email']])) !== null) {
            $in->addError('password', $err);
        }
        $logo = $this->validateOptionalLogo($request->files['logo'] ?? null, $in);
        $in->validate();

        $token = $body['bot_token'] ?? null;
        if (!$this->bot->verify(is_string($token) ? $token : null, $request->ip)) {
            throw new HttpException(400, 'bot_check_failed', 'We could not confirm you are human. Please complete the check and try again.');
        }
        if ($this->service->isSlugTaken((string) $data['slug'])) {
            throw new HttpException(409, 'slug_taken', 'That page address was already taken. Please choose another.', ['fields' => ['slug' => 'This address is already taken.']]);
        }

        /** @var array{business_name: string, slug: string, owner_name: string, owner_first_name: ?string, owner_middle_name: ?string, owner_last_name: ?string, owner_suffix: ?string, email: string, phone: string, password: string, city: string, barangay: ?string, address_line: ?string, province: ?string, postal_code: ?string, plan: string} $data */
        $result = $this->service->register($data, $request, $logo, $this->uploadRoot);
        return Response::ok([
            'business' => $result['business'],
            'owner' => $result['owner'],
            'login_path' => '/sites/' . $result['business']['slug'] . '/admin/login',
        ], null, 201);
    }

    /** @return ?array{tmp_name: string, ext: string, mime: string, size: int} */
    private function validateOptionalLogo(mixed $file, Input $in): ?array
    {
        if ($file === null || !is_array($file)) {
            return null;
        }
        $uploadError = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($uploadError === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if ($uploadError !== UPLOAD_ERR_OK) {
            $in->addError('logo', 'Logo upload failed. Please try a smaller image file.');
            return null;
        }
        $tmpPath = $file['tmp_name'] ?? null;
        if (!is_string($tmpPath) || !is_file($tmpPath) || !is_readable($tmpPath)) {
            $in->addError('logo', 'Uploaded logo file could not be read.');
            return null;
        }
        $size = (int) filesize($tmpPath);
        if ($size <= 0 || $size > $this->maxUploadBytes) {
            $maxMb = (int) round($this->maxUploadBytes / 1_048_576);
            $in->addError('logo', "Logo must be smaller than {$maxMb}MB.");
            return null;
        }
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = (string) $finfo->file($tmpPath);
        if (!isset(self::ALLOWED_LOGO_MIMES[$mime])) {
            $in->addError('logo', 'Only JPEG, PNG, and WebP images are allowed for business logos.');
            return null;
        }
        return [
            'tmp_name' => $tmpPath,
            'ext' => self::ALLOWED_LOGO_MIMES[$mime],
            'mime' => $mime,
            'size' => $size,
        ];
    }
}
