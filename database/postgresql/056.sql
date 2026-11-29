-- Personal work modes and public order monitoring.
CREATE TABLE workspace_profiles (
 organization_id BIGINT NOT NULL, user_id BIGINT NOT NULL, modes TEXT NOT NULL,
 PRIMARY KEY (organization_id,user_id),
 FOREIGN KEY (organization_id,user_id) REFERENCES organization_members(organization_id,user_id) ON DELETE CASCADE
);
CREATE TABLE market_subscriptions (
 organization_id BIGINT NOT NULL, user_id BIGINT NOT NULL, source_key TEXT NOT NULL,
 read_event BIGINT NOT NULL DEFAULT 0, PRIMARY KEY (organization_id,user_id,source_key),
 FOREIGN KEY (organization_id,user_id) REFERENCES organization_members(organization_id,user_id) ON DELETE CASCADE
);
CREATE TABLE market_topics (
 id BIGSERIAL PRIMARY KEY, source_key TEXT NOT NULL, remote_id BIGINT NOT NULL, url TEXT NOT NULL,
 title TEXT NOT NULL, thread_title TEXT, feed_hash TEXT NOT NULL, replies BIGINT NOT NULL, published_at BIGINT NOT NULL,
 changed_at BIGINT NOT NULL, UNIQUE (source_key,remote_id), UNIQUE(id,source_key)
);
CREATE TABLE market_follows (
 organization_id BIGINT NOT NULL, user_id BIGINT NOT NULL, source_key TEXT NOT NULL, topic_id BIGINT NOT NULL,
 after_event BIGINT NOT NULL DEFAULT 0, PRIMARY KEY (organization_id,user_id,topic_id),
 FOREIGN KEY (organization_id,user_id,source_key) REFERENCES market_subscriptions(organization_id,user_id,source_key) ON DELETE CASCADE,
 FOREIGN KEY (topic_id,source_key) REFERENCES market_topics(id,source_key) ON DELETE CASCADE
);
CREATE INDEX market_follows_topic ON market_follows(topic_id);
CREATE TABLE market_polls (
 source_key TEXT NOT NULL, remote_id BIGINT NOT NULL DEFAULT 0, next_at BIGINT NOT NULL DEFAULT 0,
 lease TEXT NOT NULL DEFAULT '', lease_until BIGINT NOT NULL DEFAULT 0,
 last_ok BIGINT NOT NULL DEFAULT 0, last_error TEXT NOT NULL DEFAULT '', failures BIGINT NOT NULL DEFAULT 0,
 etag TEXT NOT NULL DEFAULT '', modified TEXT NOT NULL DEFAULT '', snapshot TEXT NOT NULL DEFAULT '',
 PRIMARY KEY (source_key,remote_id)
);
CREATE TABLE market_events (
 id BIGSERIAL PRIMARY KEY, topic_id BIGINT NOT NULL REFERENCES market_topics(id) ON DELETE CASCADE,
 stream TEXT NOT NULL, kind TEXT NOT NULL, detail TEXT NOT NULL, observed_at BIGINT NOT NULL
);
CREATE INDEX market_events_topic ON market_events(topic_id,id);
CREATE TABLE market_task_links (
 project_id BIGINT NOT NULL REFERENCES projects(id), topic_id BIGINT NOT NULL REFERENCES market_topics(id),
 task_id BIGINT NOT NULL, PRIMARY KEY (project_id,topic_id),
 FOREIGN KEY (project_id,task_id) REFERENCES tasks(project_id,id) ON DELETE CASCADE
);
CREATE TABLE market_post_state (
 topic_id BIGINT NOT NULL REFERENCES market_topics(id) ON DELETE CASCADE, post_id BIGINT NOT NULL,
 digest TEXT NOT NULL, PRIMARY KEY(topic_id,post_id)
);
