-- Tier B metrics schema: views in carpoolear_metrics over the production Carpoolear database.
-- No application runtime access; analyst / reporting use only.
--
-- Run as a MySQL admin (password via prompt, not in this file):
--   mysql -u ADMIN_USER -p carpoolear < database/sql/carpoolear_metrics_views.up.sql
-- Or from the mysql client: SOURCE database/sql/carpoolear_metrics_views.up.sql
--
-- Optional: override which database views read from (defaults to carpoolear):
--   mysql -u ADMIN_USER -p --init-command="SET @CARPOOLEAR_SOURCE_DB='my_carpoolear';" carpoolear < database/sql/carpoolear_metrics_views.up.sql

-- Temporary procedure DDL is unqualified; default schema must be set (not the metrics DB).
USE `carpoolear`;

SET @CARPOOLEAR_SOURCE_DB = IFNULL(@CARPOOLEAR_SOURCE_DB, 'carpoolear');
SET @CARPOOLEAR_METRICS_DB = 'carpoolear_metrics';

SET @ddl = CONCAT(
  'CREATE DATABASE IF NOT EXISTS `', @CARPOOLEAR_METRICS_DB, '` ',
  'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
);
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

DROP PROCEDURE IF EXISTS `carpoolear_metrics_create_view`;

DELIMITER $$

CREATE PROCEDURE `carpoolear_metrics_create_view`(
  IN p_source VARCHAR(64),
  IN p_metrics VARCHAR(64),
  IN p_table VARCHAR(64),
  IN p_exclude_csv TEXT
)
create_view: BEGIN
  DECLARE v_exists INT DEFAULT 0;
  DECLARE v_cols TEXT;
  DECLARE v_sql TEXT;

  SELECT COUNT(*) INTO v_exists
  FROM information_schema.tables
  WHERE table_schema = p_source
    AND table_name = p_table
    AND table_type = 'BASE TABLE';

  IF v_exists = 0 THEN
    LEAVE create_view;
  END IF;

  SELECT GROUP_CONCAT(CONCAT('`', column_name, '`') ORDER BY ordinal_position SEPARATOR ', ')
  INTO v_cols
  FROM information_schema.columns
  WHERE table_schema = p_source
    AND table_name = p_table
    AND (
      p_exclude_csv IS NULL
      OR p_exclude_csv = ''
      OR FIND_IN_SET(column_name, p_exclude_csv) = 0
    );

  IF v_cols IS NULL OR v_cols = '' THEN
    LEAVE create_view;
  END IF;

  SET v_sql = CONCAT(
    'CREATE OR REPLACE VIEW `', p_metrics, '`.`', p_table, '` AS ',
    'SELECT ', v_cols, ' FROM `', p_source, '`.`', p_table, '`'
  );

  SET @dynamic_sql = v_sql;
  PREPARE stmt FROM @dynamic_sql;
  EXECUTE stmt;
  DEALLOCATE PREPARE stmt;
END$$

DELIMITER ;

CALL carpoolear_metrics_create_view(@CARPOOLEAR_SOURCE_DB, @CARPOOLEAR_METRICS_DB, 'trips', 'description,enc_path');
CALL carpoolear_metrics_create_view(@CARPOOLEAR_SOURCE_DB, @CARPOOLEAR_METRICS_DB, 'trip_searches', NULL);
CALL carpoolear_metrics_create_view(@CARPOOLEAR_SOURCE_DB, @CARPOOLEAR_METRICS_DB, 'trips_points', NULL);
CALL carpoolear_metrics_create_view(@CARPOOLEAR_SOURCE_DB, @CARPOOLEAR_METRICS_DB, 'trip_routes', NULL);
CALL carpoolear_metrics_create_view(@CARPOOLEAR_SOURCE_DB, @CARPOOLEAR_METRICS_DB, 'recurrent_trip_day', NULL);
CALL carpoolear_metrics_create_view(@CARPOOLEAR_SOURCE_DB, @CARPOOLEAR_METRICS_DB, 'rating', NULL);
CALL carpoolear_metrics_create_view(@CARPOOLEAR_SOURCE_DB, @CARPOOLEAR_METRICS_DB, 'user_visibility_trip', NULL);
CALL carpoolear_metrics_create_view(@CARPOOLEAR_SOURCE_DB, @CARPOOLEAR_METRICS_DB, 'trip_passengers', 'payment_info');
CALL carpoolear_metrics_create_view(@CARPOOLEAR_SOURCE_DB, @CARPOOLEAR_METRICS_DB, 'payment_attempts', 'payment_data');
CALL carpoolear_metrics_create_view(@CARPOOLEAR_SOURCE_DB, @CARPOOLEAR_METRICS_DB, 'donations', NULL);
CALL carpoolear_metrics_create_view(@CARPOOLEAR_SOURCE_DB, @CARPOOLEAR_METRICS_DB, 'donation_tiers', NULL);
CALL carpoolear_metrics_create_view(@CARPOOLEAR_SOURCE_DB, @CARPOOLEAR_METRICS_DB, 'donation_payments', 'external_reference');
CALL carpoolear_metrics_create_view(@CARPOOLEAR_SOURCE_DB, @CARPOOLEAR_METRICS_DB, 'donation_subscriptions', 'external_reference');
CALL carpoolear_metrics_create_view(@CARPOOLEAR_SOURCE_DB, @CARPOOLEAR_METRICS_DB, 'donation_subscription_charges', NULL);
CALL carpoolear_metrics_create_view(@CARPOOLEAR_SOURCE_DB, @CARPOOLEAR_METRICS_DB, 'donation_amount_adjustments', NULL);
CALL carpoolear_metrics_create_view(@CARPOOLEAR_SOURCE_DB, @CARPOOLEAR_METRICS_DB, 'active_users_per_month', NULL);
CALL carpoolear_metrics_create_view(@CARPOOLEAR_SOURCE_DB, @CARPOOLEAR_METRICS_DB, 'nodes_geo', NULL);
CALL carpoolear_metrics_create_view(@CARPOOLEAR_SOURCE_DB, @CARPOOLEAR_METRICS_DB, 'routes', NULL);
CALL carpoolear_metrics_create_view(@CARPOOLEAR_SOURCE_DB, @CARPOOLEAR_METRICS_DB, 'route_nodes', NULL);
CALL carpoolear_metrics_create_view(@CARPOOLEAR_SOURCE_DB, @CARPOOLEAR_METRICS_DB, 'campaigns', NULL);
CALL carpoolear_metrics_create_view(@CARPOOLEAR_SOURCE_DB, @CARPOOLEAR_METRICS_DB, 'campaign_milestones', NULL);
CALL carpoolear_metrics_create_view(@CARPOOLEAR_SOURCE_DB, @CARPOOLEAR_METRICS_DB, 'campaign_rewards', NULL);
CALL carpoolear_metrics_create_view(@CARPOOLEAR_SOURCE_DB, @CARPOOLEAR_METRICS_DB, 'campaign_donations', 'name,comment');
CALL carpoolear_metrics_create_view(@CARPOOLEAR_SOURCE_DB, @CARPOOLEAR_METRICS_DB, 'badges', NULL);
CALL carpoolear_metrics_create_view(@CARPOOLEAR_SOURCE_DB, @CARPOOLEAR_METRICS_DB, 'user_badges', NULL);
CALL carpoolear_metrics_create_view(@CARPOOLEAR_SOURCE_DB, @CARPOOLEAR_METRICS_DB, 'car_brands', NULL);
CALL carpoolear_metrics_create_view(@CARPOOLEAR_SOURCE_DB, @CARPOOLEAR_METRICS_DB, 'car_models', NULL);
CALL carpoolear_metrics_create_view(@CARPOOLEAR_SOURCE_DB, @CARPOOLEAR_METRICS_DB, 'car_colors', NULL);
CALL carpoolear_metrics_create_view(@CARPOOLEAR_SOURCE_DB, @CARPOOLEAR_METRICS_DB, 'trip_contribution_overcharge_reports', NULL);

DROP PROCEDURE IF EXISTS `carpoolear_metrics_create_view`;