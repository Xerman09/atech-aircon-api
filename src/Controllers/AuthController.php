<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Audit\AuditLogger;
use App\Auth\AuthService;
use App\Auth\Guard;
use App\Auth\TokenService;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Security\RateLimiter;
use App\Support\Input;
use App\Support\Time;

final class AuthController
{
    public const LOGIN_MAX_PER_WINDOW = 10;
    public const LOGIN_WINDOW_SECONDS = 900;

    public function __construct(
        private readonly AuthService $auth,
        private readonly TokenService $tokens,
        private readonly RateLimiter $limiter,
        private readonly AuditLogger $audit,
        private readonly int $loginMaxPerWindow = self::LOGIN_MAX_PER_WINDOW,
    ) {
    }

    /** POST /v1/auth/login  { email, password, business_slug?, remember_me? } */
    public function login(Request $request): Response
    {
        $this->limiter->hit('login:' . $request->ip, $this->loginMaxPerWindow, self::LOGIN_WINDOW_SECONDS);
        $body = $request->json();
        $in = new Input($body);
        $email = $in->email('email');
        $password = $in->password('password');
        $slug = $in->slug('business_slug', false);
        $in->validate();

        $rawRemember = $body['remember_me'] ?? false;
        if (!is_bool($rawRemember)) {
            throw HttpException::validation(['remember_me' => 'remember_me must be true or false.']);
        }

        $result = $this->auth->login((string) $email, (string) $password, $slug, $request, $rawRemember);
        return Response::ok([
            'token' => $result['token'],
            'token_type' => 'Bearer',
            'expires_at' => Time::iso($result['expires_at']),
            'remember_me' => $result['remember_me'],
            'user' => $result['user'],
        ]);
    }

    /** GET /v1/auth/me */
    public function me(Request $request): Response
    {
        return Response::ok($this->auth->profile(Guard::auth($request)->userId));
    }

    /** POST /v1/auth/logout — revokes the token used for this request. */
    public function logout(Request $request): Response
    {
        $ctx = Guard::auth($request);
        $this->tokens->revoke($ctx->tokenId, $ctx->userId);
        $this->audit->log('auth.logout', $this->auditCtx($request) + ['new' => ['token_id' => $ctx->tokenId]]);
        return Response::ok(['revoked' => 1]);
    }

    /** POST /v1/auth/logout-all — revokes every active token of the current user. */
    public function logoutAll(Request $request): Response
    {
        $ctx = Guard::auth($request);
        $count = $this->tokens->revokeAllForUser($ctx->userId, $ctx->userId);
        $this->audit->log('auth.logout_all', $this->auditCtx($request) + ['new' => ['revoked' => $count]]);
        return Response::ok(['revoked' => $count]);
    }

    private function auditCtx(Request $request): array
    {
        $ctx = Guard::auth($request);
        return ['business_id' => $ctx->businessId, 'user_id' => $ctx->userId, 'entity_type' => 'user', 'entity_id' => $ctx->userId, 'ip' => $request->ip, 'user_agent' => $request->userAgent(), 'request_id' => $request->requestId];
    }
}
