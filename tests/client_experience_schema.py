"""Exercise the actual schema-54 migration and portal delivery constraints."""
import hashlib,json,runpy,sqlite3,subprocess,tempfile,unittest
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
class ClientExperienceSchema(unittest.TestCase):
    def setUp(self):
        tmp=tempfile.TemporaryDirectory();self.addCleanup(tmp.cleanup)
        _,_,path=runpy.run_path(str(ROOT/'tests/recovery.py'))['seed'](Path(tmp.name),53)
        self.db=sqlite3.connect(path);self.addCleanup(self.db.close);self.db.execute('PRAGMA foreign_keys=ON')
        self.old={n:self.db.execute(f'SELECT * FROM "{n}"').fetchall() for n, in self.db.execute("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")}
        p=ROOT/'database/054.sql';self.db.executescript(p.read_text());self.db.execute('INSERT INTO schema_migrations(version,sha256,origin) VALUES(?,?,?)',(54,hashlib.sha256(p.read_bytes()).hexdigest(),'applied'));self.db.execute('PRAGMA user_version=54')
    def test_existing_rows_and_inventory(self):
        for n,rows in self.old.items():
            if n!='schema_migrations':self.assertEqual(rows,self.db.execute(f'SELECT * FROM "{n}"').fetchall(),n)
        for migration in sorted((ROOT/'database').glob('[0-9][0-9][0-9].sql')):
            if int(migration.stem) > 54:
                self.db.executescript(migration.read_text())
        inv=json.loads(subprocess.check_output(['php','-r',"require 'app/bootstrap.php';echo json_encode(array_keys(\\Workspace\\TRANSFER_TABLES));"],cwd=ROOT))
        self.assertEqual(set(inv)|{'schema_migrations'},{n for n, in self.db.execute("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")})
        self.assertEqual(self.db.execute('PRAGMA foreign_key_check').fetchall(),[])
    def test_scope_and_idempotency(self):
        self.db.executescript("""
        INSERT INTO counterparties(id,organization_id,name) VALUES(1,2,'Client');
        INSERT INTO counterparty_contacts(id,organization_id,counterparty_id,name,email) VALUES(1,2,1,'Alice','alice@example.test');
        INSERT INTO client_orders(id,organization_id,project_id,counterparty_id,contact_id,title,request_text,client_name,contact_name,contact_email,created_by,created_at)
        VALUES(1,2,2,1,1,'Order','Brief','Client','Alice','alice@example.test',1,1),(2,2,2,1,1,'Other','Private','Client','Alice','alice@example.test',1,1);
        INSERT INTO documents(id,project_id,title,kind) VALUES(2,2,'Client agreement','contract');
        INSERT INTO document_versions(document_id,revision,sha256,bytes,actor_id) VALUES(2,1,printf('%064d',1),X'255044462d312e340a2525454f46',1);
        INSERT INTO guest_invites(id,organization_id,project_id,document_id,revision,email,token_hash,created_by,expires_at,issuer,subject,accepted_at,access_until)
        VALUES(1,2,2,2,1,'alice@example.test',printf('%064d',1),1,1000,'issuer','alice',1,2000);
        INSERT INTO client_order_guests(guest_id,project_id,order_id) VALUES(1,2,1);
        """)
        with self.assertRaises(sqlite3.IntegrityError):self.db.execute('INSERT INTO client_reminder_consent VALUES(1,2,2,1,10)')
        self.db.execute('INSERT INTO client_reminder_consent VALUES(1,2,1,1,10)')
        with self.assertRaises(sqlite3.IntegrityError):self.db.execute('UPDATE client_reminder_consent SET enabled=2')
        sql='INSERT INTO client_reminder_deliveries(project_id,order_id,guest_id,actor_id,action_key,fingerprint,body,created_at) VALUES(?,?,?,?,?,?,?,?) ON CONFLICT(guest_id,fingerprint) DO NOTHING'
        self.db.execute(sql,(2,1,1,1,'offer:1','a'*64,'Preview',10));self.db.execute(sql,(2,1,1,1,'offer:1','a'*64,'Preview',10))
        self.assertEqual(self.db.execute('SELECT COUNT(*) FROM client_reminder_deliveries').fetchone()[0],1)
        with self.assertRaises(sqlite3.IntegrityError):self.db.execute(sql,(2,2,1,1,'offer:1','b'*64,'Other',10))
        with self.assertRaises(sqlite3.IntegrityError):self.db.execute('UPDATE client_reminder_deliveries SET read_at=9')
        self.db.execute('UPDATE client_reminder_deliveries SET read_at=11');self.assertEqual(self.db.execute('SELECT read_at FROM client_reminder_deliveries').fetchone()[0],11)
        self.assertEqual(self.db.execute('PRAGMA foreign_key_check').fetchall(),[])
if __name__=='__main__':unittest.main(verbosity=2)
