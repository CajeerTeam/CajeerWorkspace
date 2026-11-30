-- Explicit, personal, project-scoped permission to retain sampled public forum excerpts.
CREATE TABLE market_excerpt_permissions (
 organization_id INTEGER NOT NULL, user_id INTEGER NOT NULL, topic_id INTEGER NOT NULL, project_id INTEGER NOT NULL,
 retention_days INTEGER NOT NULL CHECK(retention_days BETWEEN 1 AND 30), granted_at INTEGER NOT NULL,
 PRIMARY KEY(organization_id,user_id,topic_id),
 FOREIGN KEY(organization_id,user_id,topic_id) REFERENCES market_follows(organization_id,user_id,topic_id) ON DELETE CASCADE,
 FOREIGN KEY(organization_id,project_id) REFERENCES projects(organization_id,id) ON DELETE CASCADE
);
CREATE INDEX market_excerpt_permissions_topic ON market_excerpt_permissions(topic_id);
CREATE TABLE market_excerpts (
 organization_id INTEGER NOT NULL, user_id INTEGER NOT NULL, topic_id INTEGER NOT NULL,
 post_id INTEGER NOT NULL CHECK(post_id>0), digest TEXT NOT NULL CHECK(length(digest)=64),
 observed_at INTEGER NOT NULL, expires_at INTEGER NOT NULL CHECK(expires_at>observed_at),
 excerpt TEXT NOT NULL CHECK(length(excerpt) BETWEEN 1 AND 500),
 PRIMARY KEY(organization_id,user_id,topic_id,post_id,observed_at,digest),
 FOREIGN KEY(organization_id,user_id,topic_id) REFERENCES market_excerpt_permissions(organization_id,user_id,topic_id) ON DELETE CASCADE
);
CREATE INDEX market_excerpts_expiry ON market_excerpts(expires_at);
CREATE INDEX market_excerpts_recent ON market_excerpts(organization_id,user_id,topic_id,observed_at);
