-- Personal saved queries and immutable task handoffs; no cached search results.
CREATE TABLE workspace_saved_queries (
 id INTEGER PRIMARY KEY, organization_id INTEGER NOT NULL REFERENCES organizations(id),
 user_id INTEGER NOT NULL REFERENCES users(id), project_id INTEGER,
 name TEXT NOT NULL CHECK(length(name) BETWEEN 1 AND 100),
 criteria TEXT NOT NULL CHECK(length(criteria) BETWEEN 2 AND 2000),
 created_at INTEGER NOT NULL,
 UNIQUE(organization_id,user_id,name),
 FOREIGN KEY(organization_id,project_id) REFERENCES projects(organization_id,id)
);
CREATE TABLE workspace_handoffs (
 id INTEGER PRIMARY KEY, organization_id INTEGER NOT NULL, project_id INTEGER NOT NULL,
 task_id INTEGER NOT NULL, sender_id INTEGER NOT NULL REFERENCES users(id),
 recipient_id INTEGER NOT NULL REFERENCES users(id), note TEXT NOT NULL CHECK(length(note) BETWEEN 1 AND 1000),
 task_version INTEGER NOT NULL CHECK(task_version>0), created_at INTEGER NOT NULL, read_at INTEGER,
 CHECK(sender_id<>recipient_id), UNIQUE(task_id,task_version),
 FOREIGN KEY(organization_id,project_id) REFERENCES projects(organization_id,id),
 FOREIGN KEY(project_id,task_id) REFERENCES tasks(project_id,id)
);
CREATE INDEX workspace_handoffs_inbox ON workspace_handoffs(organization_id,recipient_id,id);
CREATE INDEX workspace_handoffs_task ON workspace_handoffs(project_id,task_id,id);
-- A known PR address survives unlinking its task. Its visibility still requires
-- the currently active binding and project connection permission.
CREATE TABLE workspace_pr_refs (
 project_id INTEGER NOT NULL, repository_binding INTEGER NOT NULL,
 pr_number INTEGER NOT NULL CHECK(pr_number>0),
 PRIMARY KEY(project_id,repository_binding,pr_number),
 FOREIGN KEY(repository_binding,project_id) REFERENCES github_repositories(id,project_id)
);
INSERT INTO workspace_pr_refs(project_id,repository_binding,pr_number)
 SELECT project_id,repository_binding,number FROM github_task_links WHERE kind='pull'
 UNION SELECT t.project_id,r.repository_binding,t.pr_number FROM project_release_tasks t
 JOIN project_releases r ON r.id=t.release_id AND r.project_id=t.project_id;
-- extra_prs is a compact JSON array of validated positive integers written by
-- deliveryInput. Split it without relying on the optional SQLite JSON1 module.
WITH RECURSIVE parts(project_id,repository_binding,tail,pr_number) AS (
 SELECT d.project_id,r.repository_binding,substr(d.extra_prs,2,length(d.extra_prs)-2)||',',NULL
 FROM delivery_task_scope d JOIN project_releases r ON r.id=d.release_id AND r.project_id=d.project_id WHERE d.extra_prs<>'[]'
 UNION ALL
 SELECT project_id,repository_binding,substr(tail,instr(tail,',')+1),CAST(substr(tail,1,instr(tail,',')-1) AS INTEGER)
 FROM parts WHERE tail<>'' AND instr(tail,',')>0
)
INSERT INTO workspace_pr_refs(project_id,repository_binding,pr_number)
 SELECT DISTINCT project_id,repository_binding,pr_number FROM parts WHERE pr_number>0
 ON CONFLICT(project_id,repository_binding,pr_number) DO NOTHING;
