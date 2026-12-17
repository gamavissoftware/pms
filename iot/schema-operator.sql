-- Operator terminal storage. Additive only: nothing here changes an existing
-- PMS table. Safe to re-run.

-- What the operator counts at the end of a job. This is the only source of
-- QUALITY - a CNC cannot tell good pieces from scrap.
CREATE TABLE IF NOT EXISTS iot_production (
  id            BIGINT NOT NULL AUTO_INCREMENT,
  machine_id    INT          NOT NULL,
  entered_at    DATETIME     NOT NULL,
  shift         VARCHAR(8)   NULL,
  program       VARCHAR(128) NULL,
  part          VARCHAR(128) NULL,
  good_qty      INT          NOT NULL DEFAULT 0,
  reject_qty    INT          NOT NULL DEFAULT 0,
  reject_reason VARCHAR(64)  NULL,
  note          VARCHAR(255) NULL,
  operator      VARCHAR(64)  NULL,
  created_at    DATETIME     NOT NULL,
  PRIMARY KEY (id),
  KEY idx_prod_machine_time (machine_id, entered_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- Who assigned a downtime reason, and when. reason_code and reason_note
-- already exist on iot_state; these two record the attribution.
ALTER TABLE iot_state
  ADD COLUMN IF NOT EXISTS reason_by VARCHAR(64) NULL,
  ADD COLUMN IF NOT EXISTS reason_at DATETIME NULL;
