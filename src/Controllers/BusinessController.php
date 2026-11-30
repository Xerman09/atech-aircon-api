<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Auth\Guard;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Support\Time;
use PDO;

final class BusinessController
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** GET /v1/business — the tenant in scope (own business, or X-Business-Id for super admins). */
    public function current(Request $request): Response
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, slug, name, status, subscription_plan, subscription_status, subscription_expires_at, email, phone,
                    address_line, barangay, city, province, logo_path, primary_color, accent_color, timezone, currency, created_at
             FROM businesses WHERE id = :business_id AND is_deleted = 0'
        );
        $stmt->execute(['business_id' => Guard::businessId($request)]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw HttpException::notFound('Business not found.');
        }
        $row['id'] = (int) $row['id'];
        $row['subscription_expires_at'] = Time::iso($row['subscription_expires_at']);
        $row['created_at'] = Time::iso($row['created_at']);
        return Response::ok($row);
    }
}
