-- Run once in the panel database.
CREATE TABLE IF NOT EXISTS `renovax_topups` (
    `invoice_id` VARCHAR(64)    NOT NULL PRIMARY KEY,
    `user_id`    VARCHAR(64)    NOT NULL,
    `amount`     DECIMAL(16, 4) NOT NULL,
    `currency`   CHAR(3)        NOT NULL,
    `status`     VARCHAR(32)    NOT NULL DEFAULT 'pending',
    `credited`   DECIMAL(16, 4) NULL COMMENT 'amount added to the balance; NULL until then',
    `tx_hash`    VARCHAR(255)   NULL,
    `client_ip`  VARCHAR(45)    NOT NULL,
    `created_at` TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_user` (`user_id`),
    INDEX `idx_ip` (`client_ip`, `created_at`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;
