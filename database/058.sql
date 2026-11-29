-- Opportunity intake and immutable negotiated brief revisions.
CREATE UNIQUE INDEX opportunity_order_org ON client_orders(organization_id,id);
CREATE UNIQUE INDEX opportunity_contact_org ON counterparty_contacts(organization_id,id);
CREATE TABLE market_opportunities (
 id INTEGER PRIMARY KEY, organization_id INTEGER NOT NULL REFERENCES organizations(id),
 topic_id INTEGER NOT NULL REFERENCES market_topics(id), title TEXT NOT NULL, source_url TEXT NOT NULL,
 created_by INTEGER NOT NULL REFERENCES users(id), responsible_id INTEGER NOT NULL REFERENCES users(id),
 reply_due_on TEXT NOT NULL, decision TEXT NOT NULL DEFAULT 'pending' CHECK(decision IN ('pending','respond','skip')),
 version INTEGER NOT NULL DEFAULT 1 CHECK(version>0), created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL,
 UNIQUE(organization_id,topic_id), UNIQUE(organization_id,id)
);
CREATE INDEX market_opportunities_queue ON market_opportunities(organization_id,decision,reply_due_on,id);
CREATE TABLE market_opportunity_terms (
 opportunity_id INTEGER NOT NULL REFERENCES market_opportunities(id), revision INTEGER NOT NULL CHECK(revision>0),
 author_id INTEGER NOT NULL REFERENCES users(id), created_at INTEGER NOT NULL,
 brief TEXT NOT NULL CHECK(length(brief) BETWEEN 1 AND 4000), scope TEXT NOT NULL CHECK(length(scope) BETWEEN 1 AND 2000),
 currency TEXT NOT NULL CHECK(currency IN ('RUB','EUR','USD','PLN','GBP')),
 price_minor INTEGER NOT NULL CHECK(price_minor BETWEEN 1 AND 99999999999),
 advance_minor INTEGER NOT NULL CHECK(advance_minor BETWEEN 0 AND price_minor),
 due_on TEXT NOT NULL, payment_days INTEGER NOT NULL CHECK(payment_days BETWEEN 1 AND 90),
 PRIMARY KEY(opportunity_id,revision)
);
CREATE TABLE market_opportunity_agreements (
 opportunity_id INTEGER PRIMARY KEY, organization_id INTEGER NOT NULL, revision INTEGER NOT NULL,
 project_id INTEGER NOT NULL, contact_id INTEGER NOT NULL, agreed_by INTEGER NOT NULL REFERENCES users(id),
 agreed_at INTEGER NOT NULL, evidence TEXT NOT NULL CHECK(length(evidence) BETWEEN 1 AND 2000),
 FOREIGN KEY(organization_id,opportunity_id) REFERENCES market_opportunities(organization_id,id),
 FOREIGN KEY(opportunity_id,revision) REFERENCES market_opportunity_terms(opportunity_id,revision),
 FOREIGN KEY(organization_id,project_id) REFERENCES projects(organization_id,id),
 FOREIGN KEY(organization_id,contact_id) REFERENCES counterparty_contacts(organization_id,id)
);
CREATE TABLE market_opportunity_conversions (
 opportunity_id INTEGER PRIMARY KEY REFERENCES market_opportunity_agreements(opportunity_id), organization_id INTEGER NOT NULL,
 order_id INTEGER NOT NULL UNIQUE, offer_id INTEGER NOT NULL UNIQUE, converted_by INTEGER NOT NULL REFERENCES users(id), converted_at INTEGER NOT NULL,
 FOREIGN KEY(organization_id,opportunity_id) REFERENCES market_opportunities(organization_id,id),
 FOREIGN KEY(organization_id,order_id) REFERENCES client_orders(organization_id,id),
 FOREIGN KEY(order_id,offer_id) REFERENCES client_offers(order_id,id)
);
CREATE TABLE market_opportunity_history (
 id INTEGER PRIMARY KEY, opportunity_id INTEGER NOT NULL REFERENCES market_opportunities(id),
 actor_id INTEGER NOT NULL REFERENCES users(id), action TEXT NOT NULL, detail TEXT NOT NULL, created_at INTEGER NOT NULL
);
CREATE INDEX market_opportunity_history_card ON market_opportunity_history(opportunity_id,id);
