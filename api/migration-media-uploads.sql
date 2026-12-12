-- 0.8: photo store for trips from the iPhone's photos ('upload_storage' in config.php). Run once on an existing
-- database before switching uploads on. One row per stored file (web copy or preview) of a medium.
CREATE TABLE IF NOT EXISTS media_uploads (
  media_id CHAR(36) NOT NULL,
  kind VARCHAR(8) NOT NULL,
  trip_id CHAR(36) NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  bytes INT UNSIGNED NOT NULL,
  sha256 CHAR(64) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (media_id, kind),
  INDEX uploads_by_trip (trip_id),
  INDEX uploads_by_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
