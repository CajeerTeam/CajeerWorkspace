"""Exercise the exact migration and relationship SQL on a populated SQLite schema."""
import json, hashlib, re, sqlite3, subprocess, tempfile, unittest, runpy
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
class ConnectedSchema(unittest.TestCase):
    def setUp(self):
        tmp=tempfile.TemporaryDirectory();self.addCleanup(tmp.cleanup)
        _,_,db=runpy.run_path(str(ROOT/'tests/recovery.py'))['seed'](Path(tmp.name),51)
        self.db=sqlite3.connect(db);self.addCleanup(self.db.close);self.db.execute('PRAGMA foreign_keys=ON')
        self.db.executescript("""
        INSERT INTO users(id,email,name,role,password_hash) VALUES(2,'dev@example.test','Dev','developer','test');
        INSERT INTO organization_members VALUES(1,2,'developer');
        INSERT INTO tasks(id,project_id,title,assignee_id) VALUES(1,1,'Build',1),(2,1,'Review',2),(3,2,'Hidden',1);
        INSERT INTO github_repositories(id,project_id,repository_id,installation_id,full_name) VALUES(1,1,123,456,'owner/repo');
        INSERT INTO github_task_links(task_id,project_id,repository_binding,kind,number) VALUES(1,1,1,'pull',7),(2,1,1,'issue',999);
        INSERT INTO project_releases(id,project_id,repository_binding,repository_generation,tag,commit_sha,changelog,artifact_name,artifact_sha256,required_checks,responsible_id,creator_id,request_key,created_at)
         VALUES(1,1,1,1,'v1','aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa','notes','build.zip','aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa','[]',1,1,'fixture',1);
        INSERT INTO project_release_tasks VALUES(1,1,2,1,1,8);
        INSERT INTO delivery_task_scope VALUES(1,2,1,'Review','Done','[2,10,7]');
        """)
        self.old={n:self.db.execute(f'SELECT * FROM "{n}"').fetchall() for n, in self.db.execute("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")}
        p=ROOT/'database/052.sql';self.db.executescript(p.read_text());self.db.execute('INSERT INTO schema_migrations(version,sha256,origin) VALUES(?,?,?)',(52,hashlib.sha256(p.read_bytes()).hexdigest(),'applied'));self.db.execute('PRAGMA user_version=52')
    def test_existing_rows_and_backfill(self):
        for n,rows in self.old.items():
            if n!='schema_migrations':self.assertEqual(rows,self.db.execute(f'SELECT * FROM "{n}"').fetchall(),n)
        self.assertEqual(self.db.execute('SELECT pr_number FROM workspace_pr_refs ORDER BY pr_number').fetchall(),[(2,),(7,),(8,),(10,)])
        self.assertEqual(self.db.execute('PRAGMA foreign_key_check').fetchall(),[])
        self.db.execute('DELETE FROM github_task_links WHERE task_id=1');self.assertEqual(self.db.execute('SELECT COUNT(*) FROM workspace_pr_refs WHERE pr_number=7').fetchone()[0],1)
    def test_saved_and_handoff_constraints(self):
        self.db.execute("INSERT INTO workspace_saved_queries(organization_id,user_id,project_id,name,criteria,created_at) VALUES(1,1,1,'My view','{}',1)")
        with self.assertRaises(sqlite3.IntegrityError):self.db.execute("INSERT INTO workspace_saved_queries(organization_id,user_id,project_id,name,criteria,created_at) VALUES(1,1,2,'Hidden','{}',1)")
        self.db.execute("INSERT INTO workspace_handoffs(organization_id,project_id,task_id,sender_id,recipient_id,note,task_version,created_at) VALUES(1,1,1,1,2,'Review',2,1)")
        with self.assertRaises(sqlite3.IntegrityError):self.db.execute("INSERT INTO workspace_handoffs(organization_id,project_id,task_id,sender_id,recipient_id,note,task_version,created_at) VALUES(1,1,1,1,2,'Replay',2,1)")
        with self.assertRaises(sqlite3.IntegrityError):self.db.execute("INSERT INTO workspace_handoffs(organization_id,project_id,task_id,sender_id,recipient_id,note,task_version,created_at) VALUES(1,1,3,1,2,'Hidden',2,1)")
    def test_actual_edge_sql(self):
        edges=json.loads(subprocess.check_output(['php','-r',"require 'app/bootstrap.php';echo json_encode(\\Workspace\\connectedEdges(),JSON_THROW_ON_ERROR);"],cwd=ROOT))
        for a,b,sql,label in edges:
            pairs=self.db.execute(sql,(1,)).fetchall()
            self.db.execute(f'SELECT DISTINCT b AS target FROM ({sql}) e WHERE a=? ORDER BY b LIMIT 101',(1,2)).fetchall()
            self.db.execute(f'SELECT DISTINCT a AS target FROM ({sql}) e WHERE b=? ORDER BY a LIMIT 101',(1,2)).fetchall()
            if a=='tasks' and b=='prs' and 'extra_prs' in sql:self.assertEqual(sorted(pairs),[(2,2),(2,7),(2,10)])
        for migration in sorted((ROOT/'database').glob('[0-9][0-9][0-9].sql')):
            if int(migration.stem) > 52:
                self.db.executescript(migration.read_text())
        inventory=json.loads(subprocess.check_output(['php','-r',"require 'app/bootstrap.php';echo json_encode(array_keys(\\Workspace\\TRANSFER_TABLES));"],cwd=ROOT))
        tables={n for n, in self.db.execute("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")}
        self.assertEqual(tables,set(inventory)|{'schema_migrations'})
if __name__=='__main__':unittest.main(verbosity=2)
