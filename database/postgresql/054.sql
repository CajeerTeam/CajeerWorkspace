-- Consent is bound to the exact order invitation, not an email address.
CREATE UNIQUE INDEX client_order_guest_scope ON client_order_guests(guest_id,project_id,order_id);
CREATE TABLE client_reminder_consent (
 guest_id BIGINT PRIMARY KEY, project_id BIGINT NOT NULL, order_id BIGINT NOT NULL,
 enabled BIGINT NOT NULL CHECK(enabled IN (0,1)), changed_at BIGINT NOT NULL,
 FOREIGN KEY(guest_id,project_id,order_id) REFERENCES client_order_guests(guest_id,project_id,order_id)
);
CREATE TABLE client_reminder_deliveries (
 id BIGSERIAL PRIMARY KEY, project_id BIGINT NOT NULL, order_id BIGINT NOT NULL, guest_id BIGINT NOT NULL,
 actor_id BIGINT NOT NULL REFERENCES users(id), action_key TEXT NOT NULL CHECK(length(action_key) BETWEEN 1 AND 64),
 fingerprint TEXT NOT NULL CHECK(length(fingerprint)=64), body TEXT NOT NULL CHECK(length(body) BETWEEN 1 AND 2000),
 created_at BIGINT NOT NULL, read_at BIGINT CHECK(read_at>=created_at), UNIQUE(guest_id,fingerprint),
 FOREIGN KEY(guest_id,project_id,order_id) REFERENCES client_order_guests(guest_id,project_id,order_id)
);
CREATE INDEX client_reminder_order ON client_reminder_deliveries(order_id,id);
