-- CLIP reports and incident history store the reported patient/victim count.
ALTER TABLE clip_reports
  ADD COLUMN patient_count INT(11) NOT NULL DEFAULT 1
  AFTER incident_type;
