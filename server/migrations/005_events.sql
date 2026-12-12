CREATE TABLE events (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  kind VARCHAR(16) NOT NULL,
  event_date DATE NOT NULL,
  label VARCHAR(120) NOT NULL DEFAULT '',
  created_ms BIGINT NOT NULL,
  KEY idx_events_date (event_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE event_slots (
  event_id INT UNSIGNED NOT NULL,
  start_ms BIGINT NOT NULL,
  end_ms BIGINT NOT NULL,
  PRIMARY KEY (event_id, start_ms),
  KEY idx_event_slots_time (start_ms, end_ms),
  CONSTRAINT fk_event_slots_event FOREIGN KEY (event_id) REFERENCES events (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
