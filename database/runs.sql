CREATE TABLE IF NOT EXISTS monitor_runs (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 mode VARCHAR(16) NOT NULL,
 status VARCHAR(16) NOT NULL,
 started_at DATETIME NOT NULL,
 heartbeat_at DATETIME NOT NULL,
 finished_at DATETIME NULL,
 elapsed_ms BIGINT UNSIGNED NOT NULL DEFAULT 0,
 backlog_before INT UNSIGNED NULL,
 backlog_after INT UNSIGNED NULL,
 metrics MEDIUMTEXT NOT NULL,
 INDEX runs_status_id(status,id),
 INDEX runs_finish(finished_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
