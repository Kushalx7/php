<?php
/**
 * Global Database Connection
 * --------------------------
 * - Supports .env / system environment vars
 * - Fails gracefully with a clear error message in dev
 * - Uses strict types, secure PDO options, and utf8mb4
 */
declare(strict_types=1);

$DB_DSN  = getenv('DB_DSN')  ?: 'mysql:host=127.0.0.1;dbname=clinicapp;charset=utf8mb4';
$DB_USER = getenv('DB_USER') ?: 'root';
$DB_PASS = getenv('DB_PASS') ?: ''; // empty for XAMPP default

try {
    $pdo = new PDO($DB_DSN, $DB_USER, $DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION, // throw exceptions
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,       // fetch associative arrays
        PDO::ATTR_EMULATE_PREPARES   => false,                  // use real prepared statements
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci"
    ]);
} catch (Throwable $e) {
    // Show a detailed message in dev, generic in prod
    if (PHP_SAPI === 'cli' || strpos($_SERVER['HTTP_HOST'] ?? '', 'localhost') !== false) {
        die("<h3>Database connection failed:</h3><pre>{$e->getMessage()}</pre>");
    }
    http_response_code(500);
    echo "Database connection failed. Please try again later.";
    exit;
}

// Where reports are stored (absolute path) — update as needed
define('UPLOAD_DIR', __DIR__ . '/uploads');          // filesystem
define('UPLOAD_URL_BASE', '/uploads');               // public url segment only if needed

/**
 * -------------------------------------------------------
 * Notifications Helper
 * -------------------------------------------------------
 * Use from any page after an event (message sent, feedback submitted, etc.):
 *
 *   add_notification($pdo, $recipientUserId, 'Feedback received', 'You have new feedback from John Doe', 'feedback', [
 *       'actor_id' => 123,            // who triggered it (optional)
 *       'related'  => ['type' => 'feedback', 'id' => 55],  // any contextual data (optional)
 *       'link'     => '/doctor-dashboard.php#feedback'     // where to go (optional)
 *   ]);
 *
 * Notes:
 * - Stores extra context in the JSON `meta` column (safe even if your table only expects text; we stringify).
 * - Does NOT assume a specific notifications schema beyond columns: user_id, type, title, body, meta, created_at.
 * - Keep titles short; put details in body/meta.
 */
if (!function_exists('add_notification')) {
    /**
     * Insert a single notification row.
     *
     * @param PDO    $pdo
     * @param int    $userId   Recipient user id
     * @param string $title    Short headline (e.g., "Message received")
     * @param string $body     Brief descriptive text
     * @param string $type     Category: 'message', 'feedback', 'info', etc.
     * @param array  $meta     Optional extra context (will be JSON-encoded)
     */
    function add_notification(PDO $pdo, int $userId, string $title, string $body, string $type = 'info', array $meta = []): void
    {
        // Encode meta as JSON (fallback to '{}' for null/empty)
        $metaJson = json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

        $stmt = $pdo->prepare("
            INSERT INTO notifications (user_id, type, title, body, meta, created_at)
            VALUES (:user_id, :type, :title, :body, :meta, NOW())
        ");
        $stmt->execute([
            ':user_id' => $userId,
            ':type'    => $type,
            ':title'   => $title,
            ':body'    => $body,
            ':meta'    => $metaJson,
        ]);
    }
}

/**
 * Fetch recent notifications for a user (for headers/menus)
 *
 * Example:
 *   $notifs = get_recent_notifications($pdo, $_SESSION['user_id'], 10);
 */
if (!function_exists('get_recent_notifications')) {
    function get_recent_notifications(PDO $pdo, int $userId, int $limit = 10): array
    {
        $stmt = $pdo->prepare("
            SELECT id, type, title, body, meta, read_at, created_at
            FROM notifications
            WHERE user_id = :uid
            ORDER BY COALESCE(read_at, created_at) DESC, id DESC
            LIMIT :lim
        ");
        $stmt->bindValue(':uid', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll();

        // Decode meta JSON safely
        foreach ($rows as &$r) {
            if (isset($r['meta']) && is_string($r['meta']) && $r['meta'] !== '') {
                $decoded = json_decode($r['meta'], true);
                $r['meta'] = is_array($decoded) ? $decoded : [];
            } else {
                $r['meta'] = [];
            }
        }
        return $rows;
    }
}

/**
 * Mark a notification as read (call when the user opens the notifications panel or clicks a link)
 */
if (!function_exists('mark_notification_read')) {
    function mark_notification_read(PDO $pdo, int $notifId, int $userId): void
    {
        $stmt = $pdo->prepare("
            UPDATE notifications
            SET read_at = NOW()
            WHERE id = :id AND user_id = :uid AND read_at IS NULL
        ");
        $stmt->execute([':id' => $notifId, ':uid' => $userId]);
    }
}

/**
 * Count unread notifications for a user (for a header badge)
 */
if (!function_exists('count_unread_notifications')) {
    function count_unread_notifications(PDO $pdo, int $userId): int
    {
        $stmt = $pdo->prepare("SELECT COUNT(*) AS c FROM notifications WHERE user_id = :uid AND read_at IS NULL");
        $stmt->execute([':uid' => $userId]);
        return (int)($stmt->fetch()['c'] ?? 0);
    }
}
