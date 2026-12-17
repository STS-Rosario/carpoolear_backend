-- Tear down Tier B metrics schema (views + database).
--   mysql -u ADMIN_USER -p < database/sql/carpoolear_metrics_views.down.sql

SET @CARPOOLEAR_METRICS_DB = 'carpoolear_metrics';

DROP PROCEDURE IF EXISTS `carpoolear_metrics_drop_views`;

DELIMITER $$

CREATE PROCEDURE `carpoolear_metrics_drop_views`(IN p_metrics VARCHAR(64))
BEGIN
  DECLARE done INT DEFAULT 0;
  DECLARE v_view VARCHAR(64);
  DECLARE cur CURSOR FOR
    SELECT table_name
    FROM information_schema.tables
    WHERE table_schema = p_metrics
      AND table_type = 'VIEW'
    ORDER BY table_name;
  DECLARE CONTINUE HANDLER FOR NOT FOUND SET done = 1;

  OPEN cur;
  read_loop: LOOP
    FETCH cur INTO v_view;
    IF done THEN
      LEAVE read_loop;
    END IF;
    SET @sql = CONCAT('DROP VIEW IF EXISTS `', p_metrics, '`.`', v_view, '`');
    PREPARE stmt FROM @sql;
    EXECUTE stmt;
    DEALLOCATE PREPARE stmt;
  END LOOP;
  CLOSE cur;
END$$

DELIMITER ;

CALL carpoolear_metrics_drop_views(@CARPOOLEAR_METRICS_DB);

DROP PROCEDURE IF EXISTS `carpoolear_metrics_drop_views`;

SET @ddl = CONCAT('DROP DATABASE IF EXISTS `', @CARPOOLEAR_METRICS_DB, '`');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;