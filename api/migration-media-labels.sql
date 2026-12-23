-- 1.1 (19.12.2026): searchable labels on photos.
-- kind 'inhalt' = what is on the photo (image model on the owner's PC, place names from GPS),
-- kind 'person' = who is on the photo (face job on the owner's PC or marked by hand).
-- Face features never reach the server; only the name per photo is stored here.
CREATE TABLE IF NOT EXISTS media_labels (
  media_id CHAR(36) NOT NULL,
  trip_id CHAR(36) NOT NULL,
  kind VARCHAR(8) NOT NULL,
  label VARCHAR(80) NOT NULL,
  source VARCHAR(12) NOT NULL,
  score SMALLINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (media_id, kind, label),
  INDEX labels_by_trip (trip_id, kind),
  INDEX labels_by_label (label),
  CONSTRAINT fk_label_media FOREIGN KEY (media_id) REFERENCES media_items(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Which photo was already looked at by which job (also when nothing was found), so no photo is sent twice.
CREATE TABLE IF NOT EXISTS media_label_runs (
  media_id CHAR(36) NOT NULL,
  job VARCHAR(12) NOT NULL,
  status VARCHAR(12) NOT NULL,
  done_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (media_id, job),
  CONSTRAINT fk_label_run_media FOREIGN KEY (media_id) REFERENCES media_items(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
