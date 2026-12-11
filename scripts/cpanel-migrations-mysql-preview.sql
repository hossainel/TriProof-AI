-- TriProof v2.2 MySQL/MariaDB migration preview (NOT auto-executed)
-- Actual Laravel migration checks Schema::hasColumn before every additive ALTER.
-- Actual Laravel migration uses short utf8mb4 keys; no SQLite-only syntax.
-- Generated package output can instead contain `php artisan migrate --pretend`
-- output when a live MySQL/MariaDB connection is available.

SET NAMES utf8mb4;

-- 2026_12_11_000100_add_scan_actors_and_customer_support
ALTER TABLE users
    ADD COLUMN phone VARCHAR(32) NULL AFTER email;
CREATE UNIQUE INDEX users_phone_unique ON users (phone);

ALTER TABLE serial_registry
    ADD COLUMN owner_user_id BIGINT UNSIGNED NULL AFTER claimed_gps;
ALTER TABLE serial_registry
    ADD CONSTRAINT serial_registry_owner_user_id_foreign
    FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE SET NULL;

ALTER TABLE scan_logs
    ADD COLUMN scan_actor_type VARCHAR(32) NOT NULL DEFAULT 'customer_guest' AFTER user_role;
CREATE INDEX scan_logs_scan_actor_type_index ON scan_logs (scan_actor_type);
ALTER TABLE scan_logs
    ADD COLUMN scanner_user_id BIGINT UNSIGNED NULL AFTER scan_actor_type;
ALTER TABLE scan_logs
    ADD CONSTRAINT scan_logs_scanner_user_id_foreign
    FOREIGN KEY (scanner_user_id) REFERENCES users(id) ON DELETE SET NULL;
ALTER TABLE scan_logs
    ADD COLUMN affects_ownership TINYINT(1) NOT NULL DEFAULT 1 AFTER scanner_user_id;
CREATE INDEX scan_logs_affects_ownership_index ON scan_logs (affects_ownership);
ALTER TABLE scan_logs
    ADD COLUMN station_context VARCHAR(32) NULL AFTER affects_ownership;

ALTER TABLE users
    MODIFY role ENUM('global_buyer','factory_qa','factory_worker','factory_admin','admin','customer')
    NOT NULL DEFAULT 'global_buyer';
ALTER TABLE scan_logs
    MODIFY user_role ENUM('global_buyer','factory_qa','factory_worker','factory_admin','admin','customer')
    NOT NULL;

-- Baseline created tables are checked separately by Laravel; v2.2 migrations
-- receive these roles through upgrades of existing v1/v2 databases.

-- 2026_12_11_000200_add_pairing_fields_to_serial_registry
ALTER TABLE serial_registry
    ADD COLUMN paired_at DATETIME NULL AFTER owner_user_id;
CREATE INDEX serial_registry_paired_at_index ON serial_registry (paired_at);
ALTER TABLE serial_registry
    ADD COLUMN paired_by BIGINT UNSIGNED NULL AFTER paired_at;
ALTER TABLE serial_registry
    ADD CONSTRAINT serial_registry_paired_by_foreign
    FOREIGN KEY (paired_by) REFERENCES users(id) ON DELETE SET NULL;
ALTER TABLE serial_registry
    ADD COLUMN station_id VARCHAR(32) NULL AFTER paired_by;
CREATE INDEX serial_registry_station_id_index ON serial_registry (station_id);
