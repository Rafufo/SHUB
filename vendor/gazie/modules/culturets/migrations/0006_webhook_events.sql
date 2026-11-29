-- CulturaETS migration 0006 — processed webhook events (idempotency / replay safety).
CREATE TABLE IF NOT EXISTS `ct_webhook_events` (
  `event_id` VARCHAR(80) NOT NULL,
  `type` VARCHAR(64) NULL,
  `received_at` DATETIME NOT NULL,
  PRIMARY KEY (`event_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
