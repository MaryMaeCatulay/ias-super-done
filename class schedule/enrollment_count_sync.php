<?php

function ensureEnrollmentCountSync(mysqli $conn): void
{
    static $initialized = false;
    if ($initialized) {
        return;
    }
    $initialized = true;

    ensureEnrollmentSubjectUniqueness($conn);
    ensureEnrollmentCountTriggers($conn);
    syncSectionEnrollmentCounts($conn);
}

function ensureEnrollmentSubjectUniqueness(mysqli $conn): void
{
    $indexName = 'uniq_enrollment_subject_section';
    $stmt = $conn->prepare("SHOW INDEX FROM enrollment_subjects WHERE Key_name = ?");
    if (!$stmt) {
        return;
    }

    $stmt->bind_param('s', $indexName);
    $stmt->execute();
    $result = $stmt->get_result();
    $exists = $result && $result->num_rows > 0;
    $stmt->close();

    if ($exists) {
        return;
    }

    // Prevent duplicate section counting for the same enrollment record.
    @$conn->query("ALTER TABLE enrollment_subjects ADD UNIQUE KEY `$indexName` (`enrollment_id`, `section_id`)");
}

function ensureEnrollmentCountTriggers(mysqli $conn): void
{
    $triggers = [
        'trg_enrollment_subjects_ai_sync_count' => "
            CREATE TRIGGER trg_enrollment_subjects_ai_sync_count
            AFTER INSERT ON enrollment_subjects
            FOR EACH ROW
            BEGIN
                IF NEW.STATUS = 'Enrolled' THEN
                    UPDATE sections
                    SET enrolled_count = COALESCE(enrolled_count, 0) + 1
                    WHERE section_id = NEW.section_id;
                END IF;
            END
        ",
        'trg_enrollment_subjects_au_sync_count' => "
            CREATE TRIGGER trg_enrollment_subjects_au_sync_count
            AFTER UPDATE ON enrollment_subjects
            FOR EACH ROW
            BEGIN
                IF OLD.section_id <> NEW.section_id THEN
                    IF OLD.STATUS = 'Enrolled' THEN
                        UPDATE sections
                        SET enrolled_count = GREATEST(COALESCE(enrolled_count, 0) - 1, 0)
                        WHERE section_id = OLD.section_id;
                    END IF;
                    IF NEW.STATUS = 'Enrolled' THEN
                        UPDATE sections
                        SET enrolled_count = COALESCE(enrolled_count, 0) + 1
                        WHERE section_id = NEW.section_id;
                    END IF;
                ELSEIF OLD.STATUS <> NEW.STATUS THEN
                    IF OLD.STATUS <> 'Enrolled' AND NEW.STATUS = 'Enrolled' THEN
                        UPDATE sections
                        SET enrolled_count = COALESCE(enrolled_count, 0) + 1
                        WHERE section_id = NEW.section_id;
                    ELSEIF OLD.STATUS = 'Enrolled' AND NEW.STATUS <> 'Enrolled' THEN
                        UPDATE sections
                        SET enrolled_count = GREATEST(COALESCE(enrolled_count, 0) - 1, 0)
                        WHERE section_id = OLD.section_id;
                    END IF;
                END IF;
            END
        ",
        'trg_enrollment_subjects_ad_sync_count' => "
            CREATE TRIGGER trg_enrollment_subjects_ad_sync_count
            AFTER DELETE ON enrollment_subjects
            FOR EACH ROW
            BEGIN
                IF OLD.STATUS = 'Enrolled' THEN
                    UPDATE sections
                    SET enrolled_count = GREATEST(COALESCE(enrolled_count, 0) - 1, 0)
                    WHERE section_id = OLD.section_id;
                END IF;
            END
        ",
    ];

    foreach ($triggers as $name => $sql) {
        $stmt = $conn->prepare("SHOW TRIGGERS WHERE `Trigger` = ?");
        if (!$stmt) {
            continue;
        }
        $stmt->bind_param('s', $name);
        $stmt->execute();
        $result = $stmt->get_result();
        $exists = $result && $result->num_rows > 0;
        $stmt->close();

        if ($exists) {
            continue;
        }

        @$conn->query($sql);
    }
}

function syncSectionEnrollmentCounts(mysqli $conn): void
{
    $sql = "
        UPDATE sections s
        LEFT JOIN (
            SELECT section_id, COUNT(*) AS enrolled_total
            FROM enrollment_subjects
            WHERE STATUS = 'Enrolled'
            GROUP BY section_id
        ) es ON es.section_id = s.section_id
        SET s.enrolled_count = COALESCE(es.enrolled_total, 0)
    ";

    @$conn->query($sql);
}
