CREATE TABLE IF NOT EXISTS kl_shehrullah_exception_followups (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    detail_id BIGINT UNSIGNED NOT NULL,
    previous_date DATE NOT NULL,
    revised_date DATE NOT NULL,
    remarks TEXT NOT NULL,
    recorded_by VARCHAR(190) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (detail_id) REFERENCES kl_shehrullah_exception_details(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
