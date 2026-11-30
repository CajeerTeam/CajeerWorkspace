"""Run the actual schema-53 SQL and production quality queries on SQLite."""
import hashlib, json, re, runpy, sqlite3, subprocess, tempfile, unittest
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
class CatalogSchema(unittest.TestCase):
    def setUp(self):
        tmp=tempfile.TemporaryDirectory();self.addCleanup(tmp.cleanup)
        _,_,db=runpy.run_path(str(ROOT/'tests/recovery.py'))['seed'](Path(tmp.name),52)
        self.db=sqlite3.connect(db);self.addCleanup(self.db.close);self.db.execute('PRAGMA foreign_keys=ON')
        self.old={n:self.db.execute(f'SELECT * FROM "{n}"').fetchall() for n, in self.db.execute("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")}
        p=ROOT/'database/053.sql';self.db.executescript(p.read_text());self.db.execute('INSERT INTO schema_migrations(version,sha256,origin) VALUES(?,?,?)',(53,hashlib.sha256(p.read_bytes()).hexdigest(),'applied'));self.db.execute('PRAGMA user_version=53')
    def test_migration(self):
        for n,rows in self.old.items():
            if n!='schema_migrations':self.assertEqual(rows,self.db.execute(f'SELECT * FROM "{n}"').fetchall(),n)
        for migration in sorted((ROOT/'database').glob('[0-9][0-9][0-9].sql')):
            if int(migration.stem) > 53:
                self.db.executescript(migration.read_text())
        inv=json.loads(subprocess.check_output(['php','-r',"require 'app/bootstrap.php';echo json_encode(array_keys(\\Workspace\\TRANSFER_TABLES));"],cwd=ROOT))
        self.assertEqual(set(inv)|{'schema_migrations'},{n for n, in self.db.execute("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")})
        self.assertEqual(self.db.execute('PRAGMA foreign_key_check').fetchall(),[])
    def test_quality_and_isolation(self):
        self.db.executescript("""
        INSERT INTO users(id,email,name,role,password_hash) VALUES(2,'review@example.test','Reviewer','developer','fixture');
        INSERT INTO github_repositories(id,project_id,repository_id,installation_id,full_name) VALUES(1,1,1,1,'owner/repo'),(2,2,2,1,'owner/hidden');
        INSERT INTO catalog_services(id,project_id,name,owner_id,backup_id,oncall_id,repository_binding,runbook,created_at) VALUES(1,1,'API',1,2,1,1,'runbook',100);
        INSERT INTO infra_hosts(id,organization_id,name,panel_key,panel_target,panel_hash,panel_api,servers_key,servers_target,servers_hash,workspace_uuid,asset_uuid) VALUES(1,1,'host','panel',printf('%064d',1),printf('%064d',2),'v2','servers',printf('%064d',3),printf('%064d',4),printf('%036d',1),printf('%036d',2));
        INSERT INTO infra_environments(id,organization_id,project_id,kind,name) VALUES(1,1,1,'prod','Production'),(2,1,1,'staging','Staging');
        INSERT INTO infra_sites(id,organization_id,project_id,environment_id,host_id,remote_id,site_name) VALUES(1,1,1,1,1,1,'prod'),(2,1,1,2,1,2,'staging');
        INSERT INTO catalog_sites VALUES(1,1,1,100),(1,1,2,100);
        INSERT INTO project_releases(id,project_id,repository_binding,repository_generation,tag,commit_sha,changelog,artifact_name,artifact_sha256,required_checks,responsible_id,creator_id,request_key,created_at) VALUES(1,1,1,1,'v1',printf('%040d',1),'notes','build.zip',printf('%064d',1),'[]',1,1,'fixture',1);
        """)
        for i,site,state,started,finished in [(1,1,'succeeded',110,120),(2,1,'failed',130,140),(3,2,'succeeded',150,160),(4,1,'succeeded',90,110),(5,1,'cancelled',None,170)]:
            self.db.execute("INSERT INTO deployments(id,project_id,site_id,release_id,actor_id,actor_session,provider,target_snapshot,release_hash,request_key,execution_key,window_start,window_end,state,created_at,started_at,finished_at) VALUES(?,1,?,1,1,1,'aapanel','{}',?,?,?,1,200,?,1,?,?)",(i,site,'a'*64,str(i),f'{i:064d}',state,started,finished))
        sql=re.search(r'\$rows=query\(\$db,"(SELECT d.state,COUNT\(\*\).*?)",', (ROOT/'app/ServiceCatalog.php').read_text()).group(1)
        self.assertEqual(dict(self.db.execute(sql,(1,1,0,200))),{'succeeded':1,'failed':1})
        self.assertEqual(self.db.execute(sql,(2,1,0,200)).fetchall(),[])
        with self.assertRaises(sqlite3.IntegrityError):self.db.execute("INSERT INTO catalog_services(project_id,name,owner_id,backup_id,oncall_id,repository_binding,runbook,created_at) VALUES(1,'Other',1,2,1,2,'x',100)")
        with self.assertRaises(sqlite3.IntegrityError):self.db.execute('INSERT INTO catalog_sites VALUES(2,1,1,100)')
        self.db.execute("INSERT INTO catalog_shifts(project_id,service_id,actor_id,from_id,to_id,service_version,note,created_at) VALUES(1,1,1,1,2,2,'context',120)")
        with self.assertRaises(sqlite3.IntegrityError):self.db.execute("INSERT INTO catalog_shifts(project_id,service_id,actor_id,from_id,to_id,service_version,note,created_at) VALUES(1,1,1,1,2,2,'duplicate',120)")
    def test_review_age_and_shift_selection(self):
        self.db.executescript("""
        INSERT INTO users(id,email,name,role,password_hash) VALUES(2,'review@example.test','Reviewer','developer','fixture'),(3,'duty@example.test','Duty','manager','fixture');
        INSERT INTO github_repositories(id,project_id,repository_id,installation_id,full_name) VALUES(1,1,1,1,'owner/repo');
        INSERT INTO tasks(id,project_id,title,assignee_id) VALUES(1,1,'Build',2);
        INSERT INTO lead_review_events(id,project_id,task_id,repository_binding,generation,link_version,pr_number,head_sha,reviewer_id,actor_id,previous_id,operation,state,note,created_at)
        VALUES(1,1,1,1,1,1,1,printf('%040d',1),1,1,NULL,'assign','pending','Review',100),(2,1,1,1,1,1,1,printf('%040d',1),3,1,1,'replace','pending','Replacement',150);
        INSERT INTO catalog_services(id,project_id,name,owner_id,backup_id,oncall_id,repository_binding,runbook,created_at) VALUES(1,1,'API',1,2,1,1,'runbook',100);
        INSERT INTO infra_hosts(id,organization_id,name,panel_key,panel_target,panel_hash,panel_api,servers_key,servers_target,servers_hash,workspace_uuid,asset_uuid) VALUES(1,1,'host','panel',printf('%064d',1),printf('%064d',2),'v2','servers',printf('%064d',3),printf('%064d',4),printf('%036d',1),printf('%036d',2));
        INSERT INTO infra_environments(id,organization_id,project_id,kind,name) VALUES(1,1,1,'prod','Production');
        INSERT INTO infra_sites(id,organization_id,project_id,environment_id,host_id,remote_id,site_name) VALUES(1,1,1,1,1,1,'prod');
        INSERT INTO catalog_sites VALUES(1,1,1,100);
        INSERT INTO ops_services(id,project_id,site_id,name,recovery_minutes,target_bp,created_at) VALUES(1,1,1,'Ops',60,9000,100);
        """)
        for id,owner in [(1,1),(2,3)]:
            self.db.execute("INSERT INTO incidents(id,organization_id,project_id,source,fingerprint,condition_code,object_id,environment,responsible_id,severity,detected_at,first_signal_at,last_signal_at,response_due,state) VALUES(?,1,1,'servers',?,'servers.offline',1,'prod',?,'error',100,100,100,200,'open')",(id,f'{id:064d}',owner))
            self.db.execute('INSERT INTO ops_service_incidents(project_id,service_id,incident_id,recovery_minutes,linked_at) VALUES(1,1,?,60,100)',(id,))
        source=(ROOT/'app/ServiceCatalog.php').read_text()
        coordination=(ROOT/'app/TeamCoordination.php').read_text()
        sql=re.search(r'\$sql="(SELECT r\.\*,t\.title,t\.assignee_id,t\.due_on,.*?NOT EXISTS\(SELECT 1 FROM lead_review_events n WHERE n.previous_id=r.id\))"',coordination).group(1)+' ORDER BY waiting_since,r.id LIMIT 101' 
        self.db.row_factory=sqlite3.Row
        rows=self.db.execute(sql,(1,)).fetchall();self.assertEqual(len(rows),1);self.assertEqual((rows[0]['id'],rows[0]['waiting_since'],rows[0]['created_at']),(2,100,150))
        sql=re.search(r'\$ids=query\(\$db,"(SELECT i\.id FROM catalog_sites.*? ORDER BY i\.id)",',source).group(1)
        self.assertEqual([r[0] for r in self.db.execute(sql,(1,1,1))],[1]);self.assertEqual(self.db.execute(sql,(2,1,1)).fetchall(),[])
if __name__=='__main__':unittest.main(verbosity=2)
