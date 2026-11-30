"""Execute real migration 59 and the shared queue query on SQLite."""
import hashlib,json,re,runpy,sqlite3,tempfile,unittest
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
class Coordination(unittest.TestCase):
    def test_upgrade_and_scope(self):
        with tempfile.TemporaryDirectory() as tmp:
            _,_,path=runpy.run_path(str(ROOT/'tests/recovery.py'))['seed'](Path(tmp),58)
            with sqlite3.connect(path) as db:
                db.execute('PRAGMA foreign_keys=ON')
                db.executescript('''
                INSERT INTO users(id,email,name,role,password_hash) VALUES(2,'review@example.test','Reviewer','developer','fixture'),(3,'duty@example.test','Duty','manager','fixture');
                INSERT INTO github_repositories(id,project_id,repository_id,installation_id,full_name) VALUES(1,1,1,1,'owner/repo'),(2,2,2,1,'owner/hidden');
                INSERT INTO tasks(id,project_id,title,assignee_id,due_on) VALUES(1,1,'Build',2,'2030-01-02'),(2,2,'Private',2,'2030-01-01');
                INSERT INTO lead_review_events(id,project_id,task_id,repository_binding,generation,link_version,pr_number,head_sha,reviewer_id,actor_id,previous_id,operation,state,note,created_at)
                VALUES(1,1,1,1,1,1,1,printf('%040d',1),1,1,NULL,'assign','pending','Review',100),(2,1,1,1,1,1,1,printf('%040d',1),3,1,1,'replace','pending','Replacement',150),(3,2,2,2,1,1,1,printf('%040d',2),1,1,NULL,'assign','pending','Other',120);
                INSERT INTO catalog_services(id,project_id,name,owner_id,backup_id,oncall_id,repository_binding,runbook,created_at) VALUES(1,1,'API',1,2,1,1,'runbook',100);
                INSERT INTO catalog_shifts(id,project_id,service_id,actor_id,from_id,to_id,service_version,note,created_at) VALUES(1,1,1,1,1,3,2,'old',180);
                ''')
                before={n:db.execute(f'SELECT * FROM "{n}"').fetchall() for n, in db.execute("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")}
                p=ROOT/'database/059.sql';db.executescript(p.read_text());db.execute('INSERT INTO schema_migrations(version,sha256,origin) VALUES(?,?,?)',(59,hashlib.sha256(p.read_bytes()).hexdigest(),'applied'));db.execute('PRAGMA user_version=59')
                for n,rows in before.items():
                    if n!='schema_migrations':self.assertEqual(rows,db.execute(f'SELECT * FROM "{n}"').fetchall(),n)
                self.assertEqual(db.execute('SELECT COUNT(*) FROM catalog_shift_snapshots').fetchone()[0],0)
                sql=re.search(r'\$sql="(SELECT r\.\*,t\.title,t\.assignee_id,t\.due_on,.*?NOT EXISTS\(SELECT 1 FROM lead_review_events n WHERE n.previous_id=r.id\))"',(ROOT/'app/TeamCoordination.php').read_text()).group(1)+' AND r.repository_binding=? ORDER BY waiting_since,r.id'
                db.row_factory=sqlite3.Row;rows=db.execute(sql,(1,1)).fetchall();self.assertEqual([(r['id'],r['waiting_since']) for r in rows],[(2,100)])
                db.execute('INSERT INTO catalog_shift_snapshots VALUES(1,1,1,2)')
                db.execute("INSERT INTO catalog_shift_reviews VALUES(1,1,2,1,'Build',2,'2030-01-02',100,'pending')")
                with self.assertRaises(sqlite3.IntegrityError):db.execute("INSERT INTO catalog_shift_reviews VALUES(1,2,3,2,'Private',2,'2030-01-01',120,'pending')")
                with self.assertRaises(sqlite3.IntegrityError):db.execute("INSERT INTO catalog_shift_reviews VALUES(1,1,3,1,'Private',2,'2030-01-01',120,'pending')")
                with self.assertRaises(sqlite3.IntegrityError):db.execute("INSERT INTO catalog_shift_reviews VALUES(1,1,2,1,'Build',2,'2030-01-02',100,'pending')")
                db.execute("UPDATE tasks SET due_on='2030-03-01' WHERE id=1")
                self.assertEqual(db.execute('SELECT MIN(due_on) FROM catalog_shift_reviews WHERE shift_id=1').fetchone()[0],'2030-01-02')
                self.assertEqual(db.execute('PRAGMA foreign_key_check').fetchall(),[]);self.assertEqual(db.execute('PRAGMA integrity_check').fetchone()[0],'ok')
if __name__=='__main__':unittest.main(verbosity=2)
