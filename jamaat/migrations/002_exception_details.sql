CREATE TABLE IF NOT EXISTS kl_shehrullah_exception_details (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    exception_id BIGINT UNSIGNED NOT NULL,
    category VARCHAR(32) NOT NULL,
    outstanding_amount DECIMAL(15,2) NOT NULL,
    commitment_date DATE NOT NULL,
    granted_by VARCHAR(190) NOT NULL,
    reason TEXT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    cleared_at DATETIME NULL,
    pending_marker TINYINT GENERATED ALWAYS AS (IF(cleared_at IS NULL,1,NULL)) STORED,
    UNIQUE KEY one_pending (exception_id,category,pending_marker),
    INDEX due_date (commitment_date),
    FOREIGN KEY (exception_id) REFERENCES kl_shehrullah_exceptions(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
