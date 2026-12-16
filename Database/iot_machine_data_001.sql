-- Machine monitoring (MTConnect) — ingest tables.
-- Fed by the Gamavis collector running on the Thinvent industrial PC at the plant.
-- Run once per database. Additive only: nothing here touches existing PMS tables.

-- One row per physical machine. Created automatically on first sight of a device.
CREATE TABLE IF NOT EXISTS iot_machine (
  id            INT NOT NULL AUTO_INCREMENT,
  device_uuid   VARCHAR(64)  NOT NULL,
  device_name   VARCHAR(128) NOT NULL,
  display_name  VARCHAR(128) NULL,
  site          VARCHAR(64)  NOT NULL,
  serial_number VARCHAR(64)  NULL,
  last_seen_at  DATETIME     NULL,
  created_at    DATETIME     NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_machine_uuid (device_uuid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- The raw normalised stream, exactly as the machine reported it.
-- This is the permanent record; everything else is derived and can be rebuilt from it.
--
-- instance_id MUST be part of the unique key: when the MTConnect agent restarts it
-- resets its sequence numbers to zero, so seq alone is not unique over time.
CREATE TABLE IF NOT EXISTS iot_event (
  id          BIGINT NOT NULL AUTO_INCREMENT,
  machine_id  INT          NOT NULL,
  instance_id VARCHAR(32)  NOT NULL,
  seq         BIGINT       NOT NULL,
  ts          DATETIME(3)  NOT NULL,
  item_id     VARCHAR(64)  NOT NULL,
  item_name   VARCHAR(64)  NULL,
  category    ENUM('EVENT','SAMPLE','CONDITION') NOT NULL,
  type        VARCHAR(64)  NOT NULL,
  sub_type    VARCHAR(32)  NULL,
  component   VARCHAR(128) NULL,
  value_text  VARCHAR(255) NULL,
  value_num   DOUBLE       NULL,
  native_code VARCHAR(32)  NULL,
  severity    VARCHAR(16)  NULL,
  created_at  DATETIME     NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_event (machine_id, instance_id, seq, item_id),
  KEY idx_machine_ts (machine_id, ts),
  KEY idx_machine_type_ts (machine_id, type, ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- Latest value of every data item, one row each. The dashboard's live tiles read
-- this instead of scanning iot_event, which keeps the shared-hosting MySQL happy.
CREATE TABLE IF NOT EXISTS iot_current (
  machine_id INT          NOT NULL,
  item_id    VARCHAR(64)  NOT NULL,
  item_name  VARCHAR(64)  NULL,
  category   ENUM('EVENT','SAMPLE','CONDITION') NOT NULL,
  type       VARCHAR(64)  NOT NULL,
  sub_type   VARCHAR(32)  NULL,
  value_text VARCHAR(255) NULL,
  value_num  DOUBLE       NULL,
  ts         DATETIME(3)  NOT NULL,
  PRIMARY KEY (machine_id, item_id),
  KEY idx_current_type (machine_id, type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- Derived execution intervals. One open row (ended_at NULL) per machine at a time.
-- This is what availability, downtime and the shift bar are computed from.
CREATE TABLE IF NOT EXISTS iot_state (
  id          BIGINT NOT NULL AUTO_INCREMENT,
  machine_id  INT          NOT NULL,
  state       VARCHAR(32)  NOT NULL,
  mode        VARCHAR(32)  NULL,
  program     VARCHAR(128) NULL,
  started_at  DATETIME(3)  NOT NULL,
  ended_at    DATETIME(3)  NULL,
  seconds     INT          NULL,
  reason_code VARCHAR(32)  NULL,
  reason_note VARCHAR(255) NULL,
  PRIMARY KEY (id),
  KEY idx_state_machine_started (machine_id, started_at),
  KEY idx_state_open (machine_id, ended_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- Ingest audit. Answers "did batch X arrive, and what happened to it" months later.
CREATE TABLE IF NOT EXISTS iot_batch_log (
  id            BIGINT NOT NULL AUTO_INCREMENT,
  batch_id      VARCHAR(64)  NOT NULL,
  site          VARCHAR(64)  NOT NULL,
  collector_id  VARCHAR(64)  NOT NULL,
  record_count  INT          NOT NULL,
  accepted      INT          NOT NULL,
  duplicates    INT          NOT NULL,
  sent_at       DATETIME(3)  NULL,
  received_at   DATETIME(3)  NOT NULL,
  ms            INT          NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_batch (batch_id),
  KEY idx_batch_received (received_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;
