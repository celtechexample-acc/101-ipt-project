<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

function trash_management_response(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_THROW_ON_ERROR);
    exit;
}

if (!isset($_SESSION['user_id']) || !is_osa_admin($db)) {
    trash_management_response(['ok' => false, 'message' => 'Please log in to the OSA Admin account.'], 401);
}

$adminId = (int) $_SESSION['user_id'];
$categories = ['announcements', 'principal_reviews', 'teacher_requests', 'officer_requests'];
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = is_string($_GET['action'] ?? $_POST['action'] ?? null)
    ? ($_GET['action'] ?? $_POST['action'])
    : '';
$category = is_string($_GET['category'] ?? $_POST['category'] ?? null)
    ? ($_GET['category'] ?? $_POST['category'])
    : '';

if ($method === 'GET' && $action === 'list') {
    if (!in_array($category, $categories, true)) {
        trash_management_response(['ok' => false, 'message' => 'Choose a valid Trash Bin category.'], 422);
    }

    if ($category === 'announcements') {
        $stmt = $db->prepare("
            SELECT a.id, a.title, a.publish_date AS record_date, a.deleted_at,
                   a.status AS previous_status, a.details, a.audience_json
            FROM announcements a
            WHERE a.created_by = :admin_id AND a.deleted_at IS NOT NULL
            ORDER BY a.deleted_at DESC, a.updated_at DESC
            LIMIT 500
        ");
        $stmt->execute([':admin_id' => $adminId]);
        $items = $stmt->fetchAll();
        $reviews = $db->prepare("
            SELECT announcement_id, version_hash, status
            FROM announcement_approval_requests
            WHERE announcement_id IN (
                SELECT id FROM announcements WHERE created_by = :admin_id AND deleted_at IS NOT NULL
            )
            ORDER BY submitted_at DESC, id DESC
        ");
        $reviews->execute([':admin_id' => $adminId]);
        $reviewByAnnouncement = [];
        foreach ($reviews->fetchAll() as $review) {
            $id = $review['announcement_id'];
            if (isset($reviewByAnnouncement[$id])) {
                continue;
            }
            $item = null;
            foreach ($items as $candidate) {
                if ($candidate['id'] === $id) {
                    $item = $candidate;
                    break;
                }
            }
            if ($item === null) {
                continue;
            }
            $audience = json_decode((string) $item['audience_json'], true);
            if (!is_array($audience)) {
                continue;
            }
            $reviewByAnnouncement[$id] = [
                'hash' => hash('sha256', json_encode([
                    'title' => $item['title'],
                    'details' => $item['details'],
                    'publish_date' => $item['record_date'] ?? '',
                    'audience' => (static function (array $value): array {
                        ksort($value);
                        if (isset($value['student_ids']) && is_array($value['student_ids'])) {
                            $ids = array_map('intval', $value['student_ids']);
                            sort($ids);
                            $value['student_ids'] = $ids;
                        }
                        return $value;
                    })($audience),
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
                'status' => $review['status'],
                'version_hash' => $review['version_hash'],
            ];
        }
        foreach ($items as &$item) {
            $review = $reviewByAnnouncement[$item['id']] ?? null;
            if ($review !== null && hash_equals($review['hash'], $review['version_hash'])) {
                $item['previous_status'] = $review['status'] === 'approved'
                    ? 'Approved – Ready to Publish'
                    : ($review['status'] === 'pending' ? 'Pending Principal Review' : 'Changes Requested');
            } else {
                $item['previous_status'] = str_replace('_', ' ', $item['previous_status']);
            }
            unset($item['details'], $item['audience_json']);
        }
        unset($item);
    } elseif ($category === 'principal_reviews') {
        $stmt = $db->prepare("
            SELECT r.id, r.announcement_id, a.title, a.publish_date AS record_date,
                   r.trashed_at AS deleted_at, r.status AS previous_status,
                   r.review_note, r.submitted_at, r.reviewed_at,
                   u.name AS submitted_by_name, reviewer.name AS reviewer_name
            FROM announcement_approval_requests r
            JOIN announcements a ON a.id = r.announcement_id
            JOIN users u ON u.id = r.submitted_by
            LEFT JOIN users reviewer ON reviewer.id = r.reviewed_by
            WHERE a.created_by = :admin_id AND r.trashed_at IS NOT NULL
            ORDER BY r.trashed_at DESC, r.id DESC
            LIMIT 500
        ");
        $stmt->execute([':admin_id' => $adminId]);
        $items = $stmt->fetchAll();
    } else {
        $role = $category === 'teacher_requests' ? 'Teacher' : 'Officer';
        $stmt = $db->prepare("
            SELECT CAST(id AS TEXT) AS id, title, submitted_at AS record_date,
                   deleted_at, status AS previous_status, requester_name, requester_email
            FROM requests
            WHERE requester_role = :role AND deleted_at IS NOT NULL
            ORDER BY deleted_at DESC, submitted_at DESC
            LIMIT 500
        ");
        $stmt->execute([':role' => $role]);
        $items = $stmt->fetchAll();
    }

    trash_management_response(['ok' => true, 'items' => $items]);
}

if ($method !== 'POST') {
    header('Allow: GET, POST');
    trash_management_response(['ok' => false, 'message' => 'Method not allowed.'], 405);
}
if (!csrf_token_is_valid()) {
    trash_management_response(['ok' => false, 'message' => 'Your page session expired. Refresh and try again.'], 400);
}
if (!in_array($action, ['trash', 'restore', 'permanent_delete'], true)
    || !in_array($category, $categories, true)) {
    trash_management_response(['ok' => false, 'message' => 'Choose a valid Trash Bin action and category.'], 422);
}

$rawIds = is_string($_POST['ids'] ?? null) ? $_POST['ids'] : '';
try {
    $ids = json_decode($rawIds, true, 4, JSON_THROW_ON_ERROR);
} catch (JsonException) {
    trash_management_response(['ok' => false, 'message' => 'Select one or more valid records.'], 422);
}
if (!is_array($ids) || $ids === [] || count($ids) > 100) {
    trash_management_response(['ok' => false, 'message' => 'Select between 1 and 100 records.'], 422);
}
$ids = array_values(array_unique($ids, SORT_REGULAR));
foreach ($ids as $id) {
    $valid = $category === 'announcements'
        ? (is_string($id) && preg_match('/^[a-f0-9]{32}$/', $id))
        : (filter_var($id, FILTER_VALIDATE_INT) !== false && (int) $id > 0);
    if (!$valid) {
        trash_management_response(['ok' => false, 'message' => 'A selected record identifier is invalid.'], 422);
    }
}

if ($action === 'permanent_delete' && ($_POST['confirmed'] ?? null) !== '1') {
    trash_management_response(['ok' => false, 'message' => 'Confirm that the selected records should be permanently deleted.'], 422);
}

try {
    begin_sqlite_immediate($db);
    $affected = 0;
    foreach ($ids as $id) {
        if ($category === 'announcements') {
            $table = 'announcements';
            $idColumn = 'id';
            $trashedCondition = 'deleted_at IS NOT NULL';
            $activeCondition = 'deleted_at IS NULL AND status <> \'publishing\'';
            $ownerCondition = 'created_by = :admin_id';
            $params = [':record_id' => $id, ':admin_id' => $adminId];
        } elseif ($category === 'principal_reviews') {
            $table = 'announcement_approval_requests';
            $idColumn = 'id';
            $trashedCondition = 'trashed_at IS NOT NULL AND status <> \'pending\'';
            $activeCondition = 'trashed_at IS NULL AND status IN (\'approved\', \'changes_requested\')';
            $ownerCondition = 'announcement_id IN (SELECT id FROM announcements WHERE created_by = :admin_id)';
            $params = [':record_id' => (int) $id, ':admin_id' => $adminId];
        } else {
            $table = 'requests';
            $idColumn = 'id';
            $trashedCondition = 'deleted_at IS NOT NULL AND status IN (\'approved\', \'denied\')';
            $activeCondition = 'deleted_at IS NULL AND status IN (\'approved\', \'denied\')';
            $role = $category === 'teacher_requests' ? 'Teacher' : 'Officer';
            $ownerCondition = 'requester_role = :role';
            $params = [':record_id' => (int) $id, ':role' => $role];
        }

        if ($action === 'trash') {
            if ($category === 'announcements') {
                $sql = "UPDATE announcements SET deleted_at = CURRENT_TIMESTAMP, deleted_by = :admin_id,
                    updated_at = CURRENT_TIMESTAMP WHERE id = :record_id AND $ownerCondition AND $activeCondition";
            } elseif ($category === 'principal_reviews') {
                $sql = "UPDATE announcement_approval_requests SET trashed_at = CURRENT_TIMESTAMP, trashed_by = :admin_id
                    WHERE id = :record_id AND $ownerCondition AND $activeCondition";
            } else {
                $sql = "UPDATE requests SET deleted_at = CURRENT_TIMESTAMP, deleted_by = :admin_id,
                    updated_at = CURRENT_TIMESTAMP WHERE id = :record_id AND $ownerCondition AND $activeCondition";
                $params[':admin_id'] = $adminId;
            }
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            $changed = $stmt->rowCount();
        } elseif ($action === 'restore') {
            $timestampColumn = $category === 'principal_reviews' ? 'trashed_at' : 'deleted_at';
            $byColumn = $category === 'principal_reviews' ? 'trashed_by' : 'deleted_by';
            $stmt = $db->prepare("UPDATE $table SET $timestampColumn = NULL, $byColumn = NULL
                WHERE $idColumn = :record_id AND $ownerCondition AND $trashedCondition");
            $stmt->execute($params);
            $changed = $stmt->rowCount();
        } else {
            if ($category === 'announcements') {
                $record = $db->prepare("SELECT * FROM announcements WHERE id = :record_id AND $ownerCondition AND $trashedCondition");
                $record->execute($params);
                $snapshot = $record->fetch();
                if ($snapshot !== false) {
                    $reviews = $db->prepare('SELECT * FROM announcement_approval_requests WHERE announcement_id = :id');
                    $reviews->execute([':id' => $id]);
                    $recipients = $db->prepare('SELECT * FROM announcement_recipients WHERE announcement_id = :id');
                    $recipients->execute([':id' => $id]);
                    $snapshot = [
                        'announcement' => $snapshot,
                        'approval_requests' => $reviews->fetchAll(),
                        'recipients' => $recipients->fetchAll(),
                    ];
                }
            } else {
                $record = $db->prepare("SELECT * FROM $table WHERE $idColumn = :record_id AND $ownerCondition AND $trashedCondition");
                $record->execute($params);
                $snapshot = $record->fetch();
            }
            if ($snapshot === false) {
                $changed = 0;
            } else {
                $audit = $db->prepare('INSERT INTO trash_deletion_audit (module, record_id, deleted_by, snapshot_json)
                    VALUES (:module, :record_id, :deleted_by, :snapshot)');
                $audit->execute([
                    ':module' => $category,
                    ':record_id' => (string) $id,
                    ':deleted_by' => $adminId,
                    ':snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                ]);
                $delete = $db->prepare("DELETE FROM $table WHERE $idColumn = :record_id AND $ownerCondition AND $trashedCondition");
                $delete->execute($params);
                $changed = $delete->rowCount();
            }
        }

        if ($changed !== 1) {
            $db->rollBack();
            trash_management_response([
                'ok' => false,
                'message' => 'A selected record is no longer eligible for this action. Nothing was changed; refresh Trash Bin and try again.',
            ], 409);
        }
        $affected += $changed;
    }
    $db->commit();
    $message = match ($action) {
        'trash' => $affected . ' record(s) moved to Trash Bin.',
        'restore' => $affected . ' record(s) restored.',
        default => $affected . ' record(s) permanently deleted. Audit snapshots were retained.',
    };
    trash_management_response(['ok' => true, 'message' => $message, 'count' => $affected]);
} catch (Throwable $error) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    error_log('Trash Bin action failed: ' . $error->getMessage());
    trash_management_response(['ok' => false, 'message' => 'The Trash Bin action could not be completed. Please refresh and try again.'], 500);
}
