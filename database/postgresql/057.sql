-- Personal market rules and durable in-app digest delivery.
CREATE TABLE market_event_posts (
 event_id BIGINT PRIMARY KEY REFERENCES market_events(id) ON DELETE CASCADE,
 post_id BIGINT NOT NULL CHECK(post_id>0)
);
CREATE TABLE market_queries (
 id BIGSERIAL PRIMARY KEY, organization_id BIGINT NOT NULL, user_id BIGINT NOT NULL,
 name TEXT NOT NULL, keywords TEXT NOT NULL, work_type TEXT NOT NULL, source_key TEXT NOT NULL,
 UNIQUE(organization_id,user_id,name),
 FOREIGN KEY(organization_id,user_id) REFERENCES organization_members(organization_id,user_id) ON DELETE CASCADE
);
CREATE INDEX market_queries_scope ON market_queries(organization_id,user_id,source_key);
CREATE TABLE market_digest_settings (
 organization_id BIGINT NOT NULL, user_id BIGINT NOT NULL, interval_minutes BIGINT NOT NULL CHECK(interval_minutes IN (15,60,1440)),
 timezone TEXT NOT NULL, quiet_start TEXT NOT NULL, quiet_end TEXT NOT NULL,
 include_followed BIGINT NOT NULL CHECK(include_followed IN (0,1)), next_at BIGINT NOT NULL DEFAULT 0,
 PRIMARY KEY(organization_id,user_id),
 FOREIGN KEY(organization_id,user_id) REFERENCES organization_members(organization_id,user_id) ON DELETE CASCADE
);
CREATE INDEX market_digest_due ON market_digest_settings(next_at);
CREATE TABLE market_notifications (
 organization_id BIGINT NOT NULL, user_id BIGINT NOT NULL, source_key TEXT NOT NULL,
 event_id BIGINT NOT NULL REFERENCES market_events(id) ON DELETE CASCADE,
 title TEXT NOT NULL, work_type TEXT NOT NULL, matches TEXT NOT NULL,
 queued_at BIGINT NOT NULL, delivered_at BIGINT NOT NULL DEFAULT 0, read_at BIGINT NOT NULL DEFAULT 0,
 PRIMARY KEY(organization_id,user_id,event_id),
 FOREIGN KEY(organization_id,user_id,source_key) REFERENCES market_subscriptions(organization_id,user_id,source_key) ON DELETE CASCADE
);
CREATE INDEX market_notifications_pending ON market_notifications(organization_id,user_id,delivered_at,event_id);
