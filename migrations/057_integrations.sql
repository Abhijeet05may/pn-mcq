-- ------------------------------------------------------------------
--  057 — Recorded lectures, Zoom meetings for classes
--
--  Runs after 056, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/057_integrations.sql
--
--  Phase 8 of the ERP plan (decisions F2, F3). Every outside service here
--  is behind a Control Panel switch that is off until the owner gives its
--  account and switches it on (super/integrations.php).
--
--  lectures (lib/Lectures.php)
--    A recorded lecture: an unlisted YouTube video, or one on a video host
--    (Bunny Stream with signed links, VdoCipher with DRM). The video never
--    sits on this server. For a batch, or for every institute student.
--    source_ref is a Zoom recording's id, so one recording makes one
--    lecture however often Zoom sends it.
--  class_sessions.zoom_meeting_id (lib/Timetable.php)
--    The Zoom meeting made for a class, so its recording finds the class.
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS lectures (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  title       VARCHAR(160)  NOT NULL,
  provider    ENUM('youtube','bunny','vdocipher') NOT NULL,
  video_ref   VARCHAR(160)  NOT NULL,
  batch_id    INT           NULL,
  chapter_id  INT           NULL,
  session_id  INT           NULL,
  source_ref  VARCHAR(120)  NULL,
  status      ENUM('published','hidden') NOT NULL DEFAULT 'published',
  created_by  INT           NULL,
  created_at  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_lec_batch (batch_id, status),
  UNIQUE KEY uq_lec_source (source_ref)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE class_sessions
  ADD COLUMN IF NOT EXISTS zoom_meeting_id VARCHAR(30) NULL AFTER live_link,
  ADD INDEX IF NOT EXISTS idx_cs_zoom (zoom_meeting_id);
