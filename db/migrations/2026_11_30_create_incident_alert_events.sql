CREATE TABLE incident_alert_events (
  id INT(11) NOT NULL AUTO_INCREMENT,
  clip_report_id INT(11) NOT NULL,
  dispatch_id INT(11) DEFAULT NULL,
  event_type VARCHAR(40) NOT NULL,
  title VARCHAR(180) NOT NULL,
  description TEXT NOT NULL,
  created_by INT(11) DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_incident_alert_events_created (created_at, id),
  KEY idx_incident_alert_events_clip (clip_report_id),
  KEY idx_incident_alert_events_dispatch (dispatch_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
