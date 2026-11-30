-- Maintainer rotation and immutable, commit-specific OSS release evidence.
CREATE TABLE oss_line_policies (
 project_id INTEGER NOT NULL, line_id INTEGER PRIMARY KEY,
 duty_id INTEGER NOT NULL REFERENCES users(id), backup_id INTEGER NOT NULL REFERENCES users(id),
 compatibility TEXT NOT NULL, documentation_path TEXT NOT NULL,
 version INTEGER NOT NULL DEFAULT 1 CHECK(version>0), updated_at INTEGER NOT NULL,
 CHECK(duty_id<>backup_id), FOREIGN KEY(project_id,line_id) REFERENCES oss_lines(project_id,id)
);
CREATE TABLE oss_release_evidence (
 project_id INTEGER NOT NULL, line_id INTEGER NOT NULL, release_id INTEGER PRIMARY KEY,
 evidence TEXT NOT NULL, evidence_hash TEXT NOT NULL CHECK(length(evidence_hash)=64), verified_at INTEGER NOT NULL,
 FOREIGN KEY(project_id,line_id,release_id) REFERENCES oss_line_releases(project_id,line_id,id)
);
