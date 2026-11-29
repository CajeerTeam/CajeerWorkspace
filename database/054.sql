-- Consent is bound to the exact order invitation, not an email address.
CREATE UNIQUE INDEX client_order_guest_scope ON client_order_guests(guest_id,project_id,order_id);
CREATE TABLE client_reminder_consent (
 guest_id INTEGER PRIMARY KEY, project_id INTEGER NOT NULL, order_id INTEGER NOT NULL,
 enabled INTEGER NOT NULL CHECK(enabled IN (0,1)), changed_at INTEGER NOT NULL,
 FOREIGN KEY(guest_id,project_id,order_id) REFERENCES client_order_guests(guest_id,project_id,order_id)
);
CREATE TABLE client_reminder_deliveries (
 id INTEGER PRIMARY KEY, project_id INTEGER NOT NULL, order_id INTEGER NOT NULL, guest_id INTEGER NOT NULL,
 actor_id INTEGER NOT NULL REFERENCES users(id), action_key TEXT NOT NULL CHECK(length(action_key) BETWEEN 1 AND 64),
 fingerprint TEXT NOT NULL CHECK(length(fingerprint)=64), body TEXT NOT NULL CHECK(length(body) BETWEEN 1 AND 2000),
 created_at INTEGER NOT NULL, read_at INTEGER CHECK(read_at>=created_at), UNIQUE(guest_id,fingerprint),
 FOREIGN KEY(guest_id,project_id,order_id) REFERENCES client_order_guests(guest_id,project_id,order_id)
);
CREATE INDEX client_reminder_order ON client_reminder_deliveries(order_id,id);
