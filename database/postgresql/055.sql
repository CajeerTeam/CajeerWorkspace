-- Owner-approved planning alternatives and narrowly scoped external accounting review.
CREATE TABLE portfolio_scenarios (
 id BIGSERIAL PRIMARY KEY, organization_id BIGINT NOT NULL REFERENCES organizations(id),
 actor_id BIGINT NOT NULL REFERENCES users(id), request_key TEXT NOT NULL CHECK(length(request_key)=32),
 selected BIGINT NOT NULL CHECK(selected IN (1,2)), note TEXT NOT NULL CHECK(length(note) BETWEEN 1 AND 1000),
 snapshot_json TEXT NOT NULL, sha256 TEXT NOT NULL CHECK(length(sha256)=64), created_at BIGINT NOT NULL,
 UNIQUE(actor_id,request_key)
);
CREATE INDEX portfolio_scenarios_org ON portfolio_scenarios(organization_id,id);
CREATE UNIQUE INDEX finance_book_period_scope ON finance_book_periods(organization_id,entity_id,id);
CREATE TABLE accountant_grants (
 id BIGSERIAL PRIMARY KEY, organization_id BIGINT NOT NULL, entity_id BIGINT NOT NULL, period_id BIGINT NOT NULL,
 reviewer_id BIGINT NOT NULL REFERENCES users(id), issued_by BIGINT NOT NULL REFERENCES users(id),
 issued_at BIGINT NOT NULL, expires_at BIGINT NOT NULL CHECK(expires_at>issued_at), revoked_at BIGINT,
 CHECK(reviewer_id<>issued_by), CHECK(revoked_at IS NULL OR revoked_at>=issued_at),
 FOREIGN KEY(organization_id,entity_id,period_id) REFERENCES finance_book_periods(organization_id,entity_id,id)
);
CREATE INDEX accountant_grants_reviewer ON accountant_grants(reviewer_id,id);
CREATE TABLE accountant_reviews (
 id BIGSERIAL PRIMARY KEY, grant_id BIGINT NOT NULL REFERENCES accountant_grants(id),
 fingerprint TEXT NOT NULL CHECK(length(fingerprint)=64), decision TEXT NOT NULL CHECK(decision IN ('confirmed','discrepancy')),
 note TEXT NOT NULL CHECK(length(note) BETWEEN 1 AND 1000), created_at BIGINT NOT NULL,
 UNIQUE(grant_id,fingerprint)
);
