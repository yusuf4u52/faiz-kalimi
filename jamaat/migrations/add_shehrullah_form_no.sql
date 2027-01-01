-- Sequential Sherullah form numbers, allocated per Hijri year. Existing forms
-- are intentionally not backfilled; a number is assigned when a form is next
-- submitted or printed.
CREATE TABLE IF NOT EXISTS `kl_shehrullah_form_sequences` (
    `year` INT NOT NULL,
    `next_no` INT UNSIGNED NOT NULL DEFAULT 1,
    PRIMARY KEY (`year`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `kl_shehrullah_takhmeen`
    ADD COLUMN `form_no` VARCHAR(32) NULL DEFAULT NULL;

ALTER TABLE `kl_shehrullah_takhmeen`
    ADD UNIQUE KEY `uq_kl_shehrullah_takhmeen_form_no` (`form_no`);
