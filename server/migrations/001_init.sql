CREATE TABLE devices (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(64) NOT NULL UNIQUE,
  token_hash CHAR(64) NOT NULL UNIQUE,
  created_ms BIGINT NOT NULL,
  last_seen_ms BIGINT NULL,
  agent_version VARCHAR(64) NULL,
  clock_skew_ms BIGINT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE spans (
  device_id INT UNSIGNED NOT NULL,
  span_id CHAR(36) NOT NULL,
  start_ms BIGINT NOT NULL,
  end_ms BIGINT NOT NULL,
  input_polls INT UNSIGNED NOT NULL,
  app VARCHAR(128) NOT NULL,
  profile VARCHAR(64) NULL,
  end_reason VARCHAR(16) NOT NULL,
  PRIMARY KEY (device_id, span_id),
  KEY idx_spans_time (start_ms, end_ms),
  CONSTRAINT fk_spans_device FOREIGN KEY (device_id) REFERENCES devices (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE heartbeats (
  device_id INT UNSIGNED NOT NULL,
  minute_ms BIGINT NOT NULL,
  PRIMARY KEY (device_id, minute_ms),
  CONSTRAINT fk_heartbeats_device FOREIGN KEY (device_id) REFERENCES devices (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE settings (
  name VARCHAR(64) PRIMARY KEY,
  value VARCHAR(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE login_failures (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ip VARCHAR(45) NOT NULL,
  failed_ms BIGINT NOT NULL,
  KEY idx_login_failures (failed_ms, ip)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO settings (name, value) VALUES ('idle_threshold_min', '5'), ('day_cut_hour', '4');
