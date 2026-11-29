-- Logical services group existing infrastructure sites without rewriting deployment history.
CREATE TABLE catalog_services (
 id INTEGER PRIMARY KEY, project_id INTEGER NOT NULL REFERENCES projects(id),
 name TEXT NOT NULL CHECK(length(name) BETWEEN 1 AND 120),
 owner_id INTEGER NOT NULL REFERENCES users(id), backup_id INTEGER NOT NULL REFERENCES users(id),
 oncall_id INTEGER NOT NULL REFERENCES users(id), repository_binding INTEGER NOT NULL,
 runbook TEXT NOT NULL CHECK(length(runbook) BETWEEN 1 AND 4000),
 version INTEGER NOT NULL DEFAULT 1 CHECK(version>0), created_at INTEGER NOT NULL,
 UNIQUE(project_id,id), UNIQUE(project_id,name), CHECK(owner_id<>backup_id),
 FOREIGN KEY(repository_binding,project_id) REFERENCES github_repositories(id,project_id)
);
CREATE TABLE catalog_sites (
 project_id INTEGER NOT NULL, service_id INTEGER NOT NULL, site_id INTEGER NOT NULL UNIQUE,
 linked_at INTEGER NOT NULL, PRIMARY KEY(service_id,site_id),
 FOREIGN KEY(project_id,service_id) REFERENCES catalog_services(project_id,id),
 FOREIGN KEY(site_id,project_id) REFERENCES infra_sites(id,project_id)
);
CREATE TABLE catalog_shifts (
 id INTEGER PRIMARY KEY, project_id INTEGER NOT NULL, service_id INTEGER NOT NULL,
 actor_id INTEGER NOT NULL REFERENCES users(id), from_id INTEGER NOT NULL REFERENCES users(id),
 to_id INTEGER NOT NULL REFERENCES users(id), service_version INTEGER NOT NULL CHECK(service_version>1),
 note TEXT NOT NULL CHECK(length(note) BETWEEN 1 AND 2000), created_at INTEGER NOT NULL,
 CHECK(from_id<>to_id), UNIQUE(service_id,service_version),
 FOREIGN KEY(project_id,service_id) REFERENCES catalog_services(project_id,id)
);
CREATE INDEX catalog_shifts_service ON catalog_shifts(service_id,id);
