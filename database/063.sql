-- Release-scoped independent receipts, without external payloads or credentials.
CREATE TABLE delivery_integration_receipts (
 project_id INTEGER NOT NULL,
 release_id INTEGER NOT NULL,
 release_hash TEXT NOT NULL CHECK(length(release_hash)=64),
 provider TEXT NOT NULL CHECK(provider IN ('github','aapanel','servers','logs','engine','forum','book','lite','bots')),
 target_id INTEGER NOT NULL CHECK(target_id>0),
 identity_hash TEXT NOT NULL CHECK(length(identity_hash)=64),
 receipt_hash TEXT NOT NULL CHECK(length(receipt_hash)=64),
 confirmed_at INTEGER NOT NULL CHECK(confirmed_at>0),
 expires_at INTEGER CHECK(expires_at IS NULL OR expires_at>confirmed_at),
 PRIMARY KEY(project_id,release_id,release_hash,provider,target_id),
 FOREIGN KEY(release_id,project_id) REFERENCES project_releases(id,project_id),
 CHECK((provider='logs' AND expires_at IS NOT NULL) OR (provider<>'logs' AND expires_at IS NULL))
);
CREATE INDEX delivery_receipts_expiry ON delivery_integration_receipts(expires_at) WHERE expires_at IS NOT NULL;
CREATE TABLE delivery_integration_checks (
 project_id INTEGER NOT NULL,
 release_id INTEGER NOT NULL,
 release_hash TEXT NOT NULL CHECK(length(release_hash)=64),
 state TEXT NOT NULL CHECK(state IN ('matched','not_verified','unavailable')),
 checked_at INTEGER NOT NULL CHECK(checked_at>0),
 PRIMARY KEY(project_id,release_id,release_hash),
 FOREIGN KEY(release_id,project_id) REFERENCES project_releases(id,project_id)
);
