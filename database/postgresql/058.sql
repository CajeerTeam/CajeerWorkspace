-- Opportunity intake and immutable negotiated brief revisions.
CREATE UNIQUE INDEX opportunity_order_org ON client_orders(organization_id,id);
CREATE UNIQUE INDEX opportunity_contact_org ON counterparty_contacts(organization_id,id);
CREATE TABLE market_opportunities (
 id BIGSERIAL PRIMARY KEY, organization_id BIGINT NOT NULL REFERENCES organizations(id),
 topic_id BIGINT NOT NULL REFERENCES market_topics(id), title TEXT NOT NULL, source_url TEXT NOT NULL,
 created_by BIGINT NOT NULL REFERENCES users(id), responsible_id BIGINT NOT NULL REFERENCES users(id),
 reply_due_on TEXT NOT NULL, decision TEXT NOT NULL DEFAULT 'pending' CHECK(decision IN ('pending','respond','skip')),
 version BIGINT NOT NULL DEFAULT 1 CHECK(version>0), created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL,
 UNIQUE(organization_id,topic_id), UNIQUE(organization_id,id)
);
CREATE INDEX market_opportunities_queue ON market_opportunities(organization_id,decision,reply_due_on,id);
CREATE TABLE market_opportunity_terms (
 opportunity_id BIGINT NOT NULL REFERENCES market_opportunities(id), revision BIGINT NOT NULL CHECK(revision>0),
 author_id BIGINT NOT NULL REFERENCES users(id), created_at BIGINT NOT NULL,
 brief TEXT NOT NULL CHECK(length(brief) BETWEEN 1 AND 4000), scope TEXT NOT NULL CHECK(length(scope) BETWEEN 1 AND 2000),
 currency TEXT NOT NULL CHECK(currency IN ('RUB','EUR','USD','PLN','GBP')),
 price_minor BIGINT NOT NULL CHECK(price_minor BETWEEN 1 AND 99999999999),
 advance_minor BIGINT NOT NULL CHECK(advance_minor BETWEEN 0 AND price_minor),
 due_on TEXT NOT NULL, payment_days BIGINT NOT NULL CHECK(payment_days BETWEEN 1 AND 90),
 PRIMARY KEY(opportunity_id,revision)
);
CREATE TABLE market_opportunity_agreements (
 opportunity_id BIGINT PRIMARY KEY, organization_id BIGINT NOT NULL, revision BIGINT NOT NULL,
 project_id BIGINT NOT NULL, contact_id BIGINT NOT NULL, agreed_by BIGINT NOT NULL REFERENCES users(id),
 agreed_at BIGINT NOT NULL, evidence TEXT NOT NULL CHECK(length(evidence) BETWEEN 1 AND 2000),
 FOREIGN KEY(organization_id,opportunity_id) REFERENCES market_opportunities(organization_id,id),
 FOREIGN KEY(opportunity_id,revision) REFERENCES market_opportunity_terms(opportunity_id,revision),
 FOREIGN KEY(organization_id,project_id) REFERENCES projects(organization_id,id),
 FOREIGN KEY(organization_id,contact_id) REFERENCES counterparty_contacts(organization_id,id)
);
CREATE TABLE market_opportunity_conversions (
 opportunity_id BIGINT PRIMARY KEY REFERENCES market_opportunity_agreements(opportunity_id), organization_id BIGINT NOT NULL,
 order_id BIGINT NOT NULL UNIQUE, offer_id BIGINT NOT NULL UNIQUE, converted_by BIGINT NOT NULL REFERENCES users(id), converted_at BIGINT NOT NULL,
 FOREIGN KEY(organization_id,opportunity_id) REFERENCES market_opportunities(organization_id,id),
 FOREIGN KEY(organization_id,order_id) REFERENCES client_orders(organization_id,id),
 FOREIGN KEY(order_id,offer_id) REFERENCES client_offers(order_id,id)
);
CREATE TABLE market_opportunity_history (
 id BIGSERIAL PRIMARY KEY, opportunity_id BIGINT NOT NULL REFERENCES market_opportunities(id),
 actor_id BIGINT NOT NULL REFERENCES users(id), action TEXT NOT NULL, detail TEXT NOT NULL, created_at BIGINT NOT NULL
);
CREATE INDEX market_opportunity_history_card ON market_opportunity_history(opportunity_id,id);
