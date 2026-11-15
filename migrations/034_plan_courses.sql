-- ------------------------------------------------------------------
--  034 — Plans for chosen courses
--
--  Runs after 033, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/034_plan_courses.sql
--
--  A paid plan (025) may be limited to some courses (032): an SSC plan
--  for SSC CGL and SSC CHSL. A plan with no rows here is for every
--  course, which is what every plan made before this migration is, so
--  nothing changes for anyone who holds one. Read and written only
--  through lib/Plans.php; Access asks Plans::covers() whether a user's
--  plan applies to the course of the test in hand.
--
--  A student still holds one plan at a time (Plans::grant(), owner's
--  rule); a plan for two courses is one plan with two rows here.
-- ------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS plan_courses (
  plan_id    INT NOT NULL,
  course_id  INT NOT NULL,
  PRIMARY KEY (plan_id, course_id),
  KEY idx_plan_course_course (course_id),
  CONSTRAINT fk_plan_course_plan FOREIGN KEY (plan_id) REFERENCES plans(id) ON DELETE CASCADE,
  CONSTRAINT fk_plan_course_course FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
