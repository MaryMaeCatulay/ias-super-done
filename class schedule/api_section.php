<?php
error_reporting(0);
ini_set('display_errors', 0);
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');

try {
    $cfg = require __DIR__ . '/db_config.php';
    require_once __DIR__ . '/enrollment_count_sync.php';
    $conn = new mysqli($cfg['host'], $cfg['user'], $cfg['pass'], $cfg['db']);
    if ($conn->connect_error) throw new Exception('DB: ' . $conn->connect_error);
    $conn->set_charset("utf8mb4");
    ensureEnrollmentCountSync($conn);

    // GET SECTIONS
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['action']) && $_GET['action'] === 'getSections') {
        $query = "SELECT s.*,
              GREATEST(COALESCE(s.max_slots, 0) - COALESCE(s.enrolled_count, 0), 0) AS available_slots,
              sub.subject_name, sub.subject_code, sub.subject_type,
              r.room_number AS room_number
              FROM sections s
              LEFT JOIN subjects sub ON s.subject_id = sub.subject_id
              LEFT JOIN rooms r ON s.room_id = r.room_id
              ORDER BY s.section_id DESC";
        $result = $conn->query($query);
        $sections = [];
        while ($row = $result->fetch_assoc()) {
            $sections[] = $row;
        }
        echo json_encode(['success' => true, 'data' => $sections]);
        exit;
    }

    // SAVE SECTION
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'saveSection') {
        $sec_name = trim($_POST['sec_name'] ?? '');
        $sec_sub = trim($_POST['sec_sub'] ?? '');
        $sec_cat = trim($_POST['sec_cat'] ?? '');
        $sec_year = trim($_POST['sec_year'] ?? '');

        if (empty($sec_name)) {
            echo json_encode(['success' => false, 'message' => 'Section name is required']);
            exit;
        }

        // Split subjects by ' | ' to handle multiple subjects
        $subjects = array_map('trim', explode(' | ', $sec_sub));
        $subjects = array_filter($subjects); // Remove empty entries

        if (empty($subjects)) {
            echo json_encode(['success' => false, 'message' => 'At least one subject is required']);
            exit;
        }

        // Check/create period
        $pstmt = $conn->prepare("SELECT period_id FROM enrollment_periods WHERE is_active = TRUE ORDER BY period_id DESC LIMIT 1");
        $pstmt->execute();
        $presult = $pstmt->get_result();
        if ($presult->num_rows == 0) {
            $sy = date('Y') . '-' . (date('Y') + 1);
            $sem = "1st Semester";
            $sdate = date('Y-m-d');
            $edate = date('Y-m-d', strtotime('+6 months'));
            $pins = $conn->prepare("INSERT INTO enrollment_periods (school_year, semester, start_date, end_date, is_active) VALUES (?, ?, ?, ?, TRUE)");
            $pins->bind_param("ssss", $sy, $sem, $sdate, $edate);
            $pins->execute();
            $period_id = $conn->insert_id;
            $pins->close();
        } else {
            $period_id = $presult->fetch_assoc()['period_id'];
        }
        $pstmt->close();

        $created = 0;
        foreach ($subjects as $subj) {
            $subject_id = null;
            $stmt = $conn->prepare("SELECT subject_id FROM subjects WHERE subject_name = ?");
            $stmt->bind_param("s", $subj);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($result->num_rows == 0) {
                $code = strtoupper(substr($subj, 0, 3)) . date('His');
                $ins = $conn->prepare("INSERT INTO subjects (subject_code, subject_name, subject_type, units) VALUES (?, ?, ?, 3)");
                $ins->bind_param("sss", $code, $subj, $sec_cat);
                $ins->execute();
                $subject_id = $conn->insert_id;
                $ins->close();
            } else {
                $subject_id = $result->fetch_assoc()['subject_id'];
            }
            $stmt->close();

            // Insert section for this subject (default max_slots = 50)
            $ins = $conn->prepare("INSERT INTO sections (section_code, subject_id, period_id, max_slots) VALUES (?, ?, ?, 50)");
            $ins->bind_param("sii", $sec_name, $subject_id, $period_id);
            $ins->execute();
            if ($ins->affected_rows > 0) {
                $created++;
            }
            $ins->close();
        }

        if ($created > 0) {
            echo json_encode(['success' => true, 'message' => $created . ' section(s) saved!']);
        } else {
            throw new Exception('Insert failed: ' . $conn->error);
        }
        exit;
    }

    // UPDATE ENROLLED COUNT FOR A SECTION
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'updateEnrolledCount') {
        $sectionCode = trim($_POST['section_code'] ?? '');
        $enrolledCount = max(0, (int)($_POST['enrolled_count'] ?? 0));

        if ($sectionCode === '') {
            echo json_encode(['success' => false, 'message' => 'Section code is required']);
            exit;
        }

        $upd = $conn->prepare("UPDATE sections SET enrolled_count = ? WHERE section_code = ?");
        if (!$upd) {
            throw new Exception('Could not prepare update: ' . $conn->error);
        }
        $upd->bind_param('is', $enrolledCount, $sectionCode);
        $upd->execute();
        $affected = $upd->affected_rows;
        $upd->close();

        $sel = $conn->prepare("
            SELECT section_id, section_code, enrolled_count, max_slots,
                   GREATEST(COALESCE(max_slots, 0) - COALESCE(enrolled_count, 0), 0) AS available_slots
            FROM sections
            WHERE section_code = ?
            LIMIT 1
        ");
        $sel->bind_param('s', $sectionCode);
        $sel->execute();
        $result = $sel->get_result();
        $row = $result ? $result->fetch_assoc() : null;
        $sel->close();

        if (!$row) {
            echo json_encode(['success' => false, 'message' => 'Section not found']);
            exit;
        }

        echo json_encode([
            'success' => true,
            'message' => $affected >= 0 ? 'Enrolled count updated' : 'No changes made',
            'data' => $row
        ]);
        exit;
    }

    // DELETE SECTION (will first remove related schedules and enrollment subjects)
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'deleteSection') {
        $sec_id = (int)($_POST['section_id'] ?? 0);
        if ($sec_id <= 0) {
            echo json_encode(['success' => false, 'message' => 'Invalid section ID']);
            exit;
        }

        // Remove related schedule entries first to avoid foreign key constraint errors
        $delSchedules = $conn->prepare("DELETE FROM schedules WHERE section_id = ?");
        $delSchedules->bind_param('i', $sec_id);
        $delSchedules->execute();
        $delSchedules->close();

        // Also remove any enrollment_subjects tied to this section (if present)
        $delEnroll = $conn->prepare("DELETE FROM enrollment_subjects WHERE section_id = ?");
        $delEnroll->bind_param('i', $sec_id);
        $delEnroll->execute();
        $delEnroll->close();

        // Now delete the section
        $delSec = $conn->prepare("DELETE FROM sections WHERE section_id = ?");
        $delSec->bind_param('i', $sec_id);
        $delSec->execute();
        $affected = $delSec->affected_rows;
        $delSec->close();

        if ($affected > 0) {
            echo json_encode(['success' => true, 'message' => 'Section deleted']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Section not found or could not be deleted']);
        }
        exit;
    }

    echo json_encode(['success' => false, 'message' => 'Invalid action']);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Error: ' . $e->getMessage()]);
}
?>
