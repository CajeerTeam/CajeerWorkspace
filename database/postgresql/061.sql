-- Maintainer rotation and immutable, commit-specific OSS release evidence.
CREATE TABLE oss_line_policies (
 project_id BIGINT NOT NULL, line_id BIGINT PRIMARY KEY,
 duty_id BIGINT NOT NULL REFERENCES users(id), backup_id BIGINT NOT NULL REFERENCES users(id),
 compatibility TEXT NOT NULL, documentation_path TEXT NOT NULL,
 version BIGINT NOT NULL DEFAULT 1 CHECK(version>0), updated_at BIGINT NOT NULL,
 CHECK(duty_id<>backup_id), FOREIGN KEY(project_id,line_id) REFERENCES oss_lines(project_id,id)
);
CREATE TABLE oss_release_evidence (
 project_id BIGINT NOT NULL, line_id BIGINT NOT NULL, release_id BIGINT PRIMARY KEY,
 evidence TEXT NOT NULL, evidence_hash TEXT NOT NULL CHECK(length(evidence_hash)=64), verified_at BIGINT NOT NULL,
 FOREIGN KEY(project_id,line_id,release_id) REFERENCES oss_line_releases(project_id,line_id,id)
);
