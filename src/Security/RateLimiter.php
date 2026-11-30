<?php
declare(strict_types=1);

namespace App\Security;

use App\Http\HttpException;
use PDO;

/** Fixed-window counter stored in `rate_limits` (migration 002). Keys are hashed so no raw IPs are stored. */
final class RateLimiter
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** Records a hit and throws 429 when the window budget is exceeded. */
    public function hit(string $key, int $max, int $windowSeconds): void
    {
        $bucket = hash('sha256', $key);
        $stmt = $this->pdo->prepare(
            'INSERT INTO rate_limits (bucket_key, window_start, hits) VALUES (:k, NOW(), 1)
             ON DUPLICATE KEY UPDATE
               hits = IF(window_start <= NOW() - INTERVAL :w1 SECOND, 1, hits + 1),
               window_start = IF(window_start <= NOW() - INTERVAL :w2 SECOND, NOW(), window_start)'
        );
        $stmt->execute(['k' => $bucket, 'w1' => $windowSeconds, 'w2' => $windowSeconds]);
        $row = $this->pdo->prepare('SELECT hits, TIMESTAMPDIFF(SECOND, NOW(), window_start + INTERVAL :w SECOND) AS retry FROM rate_limits WHERE bucket_key = :k');
        $row->execute(['k' => $bucket, 'w' => $windowSeconds]);
        $state = $row->fetch();
        if ($state !== false && (int) $state['hits'] > $max) {
            throw HttpException::tooManyRequests(max(1, (int) $state['retry']));
        }
    }
}
