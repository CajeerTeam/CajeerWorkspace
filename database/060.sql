-- Explicit, append-only evidence links. Existing legal and financial records remain authoritative.
CREATE TABLE business_order_contracts (
 project_id INTEGER NOT NULL, order_id INTEGER NOT NULL, contract_id INTEGER NOT NULL, revision_id INTEGER NOT NULL,
 actor_id INTEGER NOT NULL REFERENCES users(id), created_at INTEGER NOT NULL, reason TEXT NOT NULL CHECK(length(reason) BETWEEN 1 AND 500),
 PRIMARY KEY(order_id,revision_id), UNIQUE(project_id,order_id,revision_id),
 FOREIGN KEY(project_id,order_id) REFERENCES client_orders(project_id,id),
 FOREIGN KEY(project_id,contract_id,revision_id) REFERENCES contract_revisions(project_id,contract_id,id)
);
CREATE INDEX business_contract_revision ON business_order_contracts(contract_id,revision_id);
CREATE UNIQUE INDEX business_change_order_identity ON pm_changes(project_id,order_id,number);
CREATE TABLE business_order_changes (
 project_id INTEGER NOT NULL, order_id INTEGER NOT NULL, revision_id INTEGER NOT NULL, change_number INTEGER NOT NULL,
 actor_id INTEGER NOT NULL REFERENCES users(id), created_at INTEGER NOT NULL, reason TEXT NOT NULL CHECK(length(reason) BETWEEN 1 AND 500),
 PRIMARY KEY(project_id,change_number),
 FOREIGN KEY(project_id,order_id,revision_id) REFERENCES business_order_contracts(project_id,order_id,revision_id),
 FOREIGN KEY(project_id,order_id,change_number) REFERENCES pm_changes(project_id,order_id,number)
);
CREATE UNIQUE INDEX business_delivery_stage_identity ON client_deliveries(project_id,stage_id,id);
CREATE UNIQUE INDEX business_stage_order_identity ON client_stages(project_id,order_id,id);
CREATE TABLE business_order_acts (
 project_id INTEGER NOT NULL, order_id INTEGER NOT NULL, revision_id INTEGER NOT NULL, preparation_id INTEGER NOT NULL, preparation_revision_id INTEGER NOT NULL,
 delivery_id INTEGER NOT NULL, stage_id INTEGER NOT NULL, actor_id INTEGER NOT NULL REFERENCES users(id), created_at INTEGER NOT NULL, reason TEXT NOT NULL CHECK(length(reason) BETWEEN 1 AND 500),
 PRIMARY KEY(preparation_revision_id),
 FOREIGN KEY(project_id,order_id,revision_id) REFERENCES business_order_contracts(project_id,order_id,revision_id),
 FOREIGN KEY(project_id,preparation_id,preparation_revision_id) REFERENCES preparation_revisions(project_id,preparation_id,id),
 FOREIGN KEY(project_id,order_id,stage_id) REFERENCES client_stages(project_id,order_id,id),
 FOREIGN KEY(project_id,stage_id,delivery_id) REFERENCES client_deliveries(project_id,stage_id,id)
);
