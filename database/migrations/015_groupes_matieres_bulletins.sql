-- Groupes de matières par niveau et appréciations de bulletin du primaire.
CREATE TABLE IF NOT EXISTS bulletin_subject_groups (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    class_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(100) NOT NULL,
    UNIQUE KEY uq_bulletin_group_name (class_id, name),
    UNIQUE KEY uq_bulletin_group_class (id, class_id),
    CONSTRAINT fk_bulletin_group_class FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bulletin_subject_group_members (
    class_id BIGINT UNSIGNED NOT NULL,
    subject_id BIGINT UNSIGNED NOT NULL,
    group_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (class_id, subject_id),
    KEY idx_bulletin_member_group (group_id, class_id),
    CONSTRAINT fk_bulletin_member_group FOREIGN KEY (group_id, class_id) REFERENCES bulletin_subject_groups(id, class_id) ON DELETE CASCADE,
    CONSTRAINT fk_bulletin_member_subject FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bulletin_subject_group_comments (
    group_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    period_id BIGINT UNSIGNED NOT NULL,
    comment VARCHAR(300) NOT NULL,
    PRIMARY KEY (group_id, student_id, period_id),
    CONSTRAINT fk_bulletin_comment_group FOREIGN KEY (group_id) REFERENCES bulletin_subject_groups(id) ON DELETE CASCADE,
    CONSTRAINT fk_bulletin_comment_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
    CONSTRAINT fk_bulletin_comment_period FOREIGN KEY (period_id) REFERENCES periods(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
