-- Personal saved queries and immutable task handoffs; no cached search results.
CREATE TABLE workspace_saved_queries (
 id BIGSERIAL PRIMARY KEY, organization_id BIGINT NOT NULL REFERENCES organizations(id),
 user_id BIGINT NOT NULL REFERENCES users(id), project_id BIGINT,
 name TEXT NOT NULL CHECK(length(name) BETWEEN 1 AND 100),
 criteria TEXT NOT NULL CHECK(length(criteria) BETWEEN 2 AND 2000),
 created_at BIGINT NOT NULL,
 UNIQUE(organization_id,user_id,name),
 FOREIGN KEY(organization_id,project_id) REFERENCES projects(organization_id,id)
);
CREATE TABLE workspace_handoffs (
 id BIGSERIAL PRIMARY KEY, organization_id BIGINT NOT NULL, project_id BIGINT NOT NULL,
 task_id BIGINT NOT NULL, sender_id BIGINT NOT NULL REFERENCES users(id),
 recipient_id BIGINT NOT NULL REFERENCES users(id), note TEXT NOT NULL CHECK(length(note) BETWEEN 1 AND 1000),
 task_version BIGINT NOT NULL CHECK(task_version>0), created_at BIGINT NOT NULL, read_at BIGINT,
 CHECK(sender_id<>recipient_id), UNIQUE(task_id,task_version),
 FOREIGN KEY(organization_id,project_id) REFERENCES projects(organization_id,id),
 FOREIGN KEY(project_id,task_id) REFERENCES tasks(project_id,id)
);
CREATE INDEX workspace_handoffs_inbox ON workspace_handoffs(organization_id,recipient_id,id);
CREATE INDEX workspace_handoffs_task ON workspace_handoffs(project_id,task_id,id);
-- A known PR address survives unlinking its task. Its visibility still requires
-- the currently active binding and project connection permission.
CREATE TABLE workspace_pr_refs (
 project_id BIGINT NOT NULL, repository_binding BIGINT NOT NULL,
 pr_number BIGINT NOT NULL CHECK(pr_number>0),
 PRIMARY KEY(project_id,repository_binding,pr_number),
 FOREIGN KEY(repository_binding,project_id) REFERENCES github_repositories(id,project_id)
);
INSERT INTO workspace_pr_refs(project_id,repository_binding,pr_number)
 SELECT project_id,repository_binding,number FROM github_task_links WHERE kind='pull'
 UNION SELECT t.project_id,r.repository_binding,t.pr_number FROM project_release_tasks t
 JOIN project_releases r ON r.id=t.release_id AND r.project_id=t.project_id;
-- Import the extra PRs already captured by the frozen delivery scope.
INSERT INTO workspace_pr_refs(project_id,repository_binding,pr_number)
 SELECT DISTINCT d.project_id,r.repository_binding,CAST(x.number AS BIGINT)
 FROM delivery_task_scope d JOIN project_releases r ON r.id=d.release_id AND r.project_id=d.project_id
 CROSS JOIN LATERAL jsonb_array_elements_text(CAST(d.extra_prs AS jsonb)) AS x(number)
 ON CONFLICT(project_id,repository_binding,pr_number) DO NOTHING;
