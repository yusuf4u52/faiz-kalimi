-- Per-person Pirsa selection for Shehrullah attendees.
ALTER TABLE `kl_shehrullah_attendees`
    ADD COLUMN `pirsa_preference` VARCHAR(1) NOT NULL DEFAULT 'N' AFTER `chair_preference`;
