-- Re-registration: a signed-in family renews for the next semester through the
-- registration wizard. The lead names the accounts it is about, so converting
-- it updates those people and their held lesson time instead of creating them.
SET @has := (SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'leads'
               AND COLUMN_NAME = 'reregistering_family_user_id');
SET @sql := IF(@has = 0,
  'ALTER TABLE leads
     ADD COLUMN reregistering_family_user_id INT DEFAULT NULL
       COMMENT ''Re-registration: the existing parent (or adult student) account; NULL = a new registration''
       AFTER source,
     ADD COLUMN keeps_current_lessons TINYINT(1) NOT NULL DEFAULT 0
       COMMENT ''Re-registration: 1 = every lesson was kept as it was, so payment in full confirms it''
       AFTER reregistering_family_user_id,
     ADD CONSTRAINT fk_lead_rereg_family FOREIGN KEY (reregistering_family_user_id) REFERENCES users(id) ON DELETE SET NULL',
  'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has := (SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lead_students'
               AND COLUMN_NAME = 'existing_student_user_id');
SET @sql := IF(@has = 0,
  'ALTER TABLE lead_students
     ADD COLUMN existing_student_user_id INT DEFAULT NULL
       COMMENT ''Re-registration: the student this row is about; converting updates them''
       AFTER guitar_ensemble,
     ADD COLUMN renewed_reservation_id INT DEFAULT NULL
       COMMENT ''Re-registration: the lesson being renewed (this semester pending, or last semester)''
       AFTER existing_student_user_id,
     ADD CONSTRAINT fk_ls_existing_student FOREIGN KEY (existing_student_user_id) REFERENCES users(id) ON DELETE SET NULL,
     ADD CONSTRAINT fk_ls_renewed_reservation FOREIGN KEY (renewed_reservation_id) REFERENCES semester_lesson_reservations(id) ON DELETE SET NULL',
  'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
