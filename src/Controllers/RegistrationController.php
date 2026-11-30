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

final class RegistrationController
{
    public const REGISTER_MAX_PER_HOUR = 5;
    public const SLUG_CHECKS_PER_MINUTE = 60;
    public const PLANS = ['free', 'starter', 'pro', 'enterprise'];

    public function __construct(
        private readonly RegistrationService $service,
        private readonly RateLimiter $limiter,
        private readonly BotVerifier $bot,
        private readonly bool $requireBot = false,
        private readonly int $registerPerHour = self::REGISTER_MAX_PER_HOUR,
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
     * { business_name, slug, owner_name, email, phone, password, city, barangay?, plan?, accept_terms: true, bot_token? }
     */
    public function register(Request $request): Response
    {
        if ($this->requireBot && !$this->bot->enabled()) {
            throw new HttpException(503, 'registration_unavailable', 'Registration is temporarily unavailable. Please try again later.');
        }
        $this->limiter->hit('register:' . $request->ip, $this->registerPerHour, 3600);
        $body = $request->json();
        $in = new Input($body);
        $data = [
            'business_name' => $in->string('business_name', true, 150, 2),
            'slug' => $in->string('slug', true, SlugPolicy::MAX),
            'owner_name' => $in->string('owner_name', true, 150, 2),
            'email' => $in->email('email'),
            'phone' => $in->phone('phone'),
            'password' => $in->password('password', 1, 256),
            'city' => $in->string('city', true, 100),
            'barangay' => $in->string('barangay', false, 100),
            'plan' => $in->oneOf('plan', self::PLANS, 'free'),
        ];
        $in->accepted('accept_terms', 'Please accept the Terms of Service and Privacy Policy.');
        if ($data['slug'] !== null && ($err = SlugPolicy::formatError($data['slug'])) !== null) {
            $in->addError('slug', $err);
        }
        if ($data['password'] !== null && ($err = PasswordHasher::policyError($data['password'])) !== null) {
            $in->addError('password', $err);
        }
        $in->validate();

        $token = $body['bot_token'] ?? null;
        if (!$this->bot->verify(is_string($token) ? $token : null, $request->ip)) {
            throw new HttpException(400, 'bot_check_failed', 'We could not confirm you are human. Please complete the check and try again.');
        }
        if ($this->service->isSlugTaken((string) $data['slug'])) {
            throw new HttpException(409, 'slug_taken', 'That page address is already taken. Please choose another.', ['fields' => ['slug' => 'This address is already taken.']]);
        }

        /** @var array{business_name: string, slug: string, owner_name: string, email: string, phone: string, password: string, city: string, barangay: ?string, plan: string} $data */
        $result = $this->service->register($data, $request);
        return Response::ok([
            'business' => $result['business'],
            'owner' => $result['owner'],
            'login_path' => '/sites/' . $result['business']['slug'] . '/admin/login',
        ], null, 201);
    }
}
