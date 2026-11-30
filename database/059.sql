-- Capture service review state at duty handoff, without changing historical shifts.
CREATE UNIQUE INDEX catalog_shifts_id_project ON catalog_shifts(id,project_id);
CREATE TABLE catalog_shift_snapshots (
 shift_id INTEGER PRIMARY KEY, project_id INTEGER NOT NULL,
 service_owner_id INTEGER NOT NULL REFERENCES users(id), backup_id INTEGER NOT NULL REFERENCES users(id),
 UNIQUE(shift_id,project_id), FOREIGN KEY(shift_id,project_id) REFERENCES catalog_shifts(id,project_id)
);
CREATE TABLE catalog_shift_reviews (
 shift_id INTEGER NOT NULL, project_id INTEGER NOT NULL, review_id INTEGER NOT NULL, task_id INTEGER NOT NULL,
 task_title TEXT NOT NULL, assignee_id INTEGER REFERENCES users(id), due_on TEXT,
 waiting_since INTEGER NOT NULL, status TEXT NOT NULL CHECK(status IN ('pending','stale','reviewer_unavailable')),
 PRIMARY KEY(shift_id,review_id), FOREIGN KEY(shift_id,project_id) REFERENCES catalog_shift_snapshots(shift_id,project_id),
 FOREIGN KEY(review_id,project_id,task_id) REFERENCES lead_review_events(id,project_id,task_id)
);
