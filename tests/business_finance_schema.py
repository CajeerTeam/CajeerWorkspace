import hashlib,runpy,sqlite3,tempfile,unittest
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
class BusinessSchema(unittest.TestCase):
 def test_upgrade(self):
  with tempfile.TemporaryDirectory() as tmp:
   _,_,path=runpy.run_path(str(ROOT/'tests/recovery.py'))['seed'](Path(tmp),59)
   with sqlite3.connect(path) as db:
    db.execute('PRAGMA foreign_keys=ON')
    before={n:db.execute(f'SELECT * FROM "{n}"').fetchall() for n, in db.execute("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")}
    db.executescript((ROOT/'database/060.sql').read_text())
    for n,rows in before.items():self.assertEqual(rows,db.execute(f'SELECT * FROM "{n}"').fetchall(),n)
    for n in ('business_order_contracts','business_order_changes','business_order_acts'):self.assertEqual(db.execute(f'SELECT COUNT(*) FROM {n}').fetchone()[0],0)
    self.assertEqual(db.execute('PRAGMA foreign_key_check').fetchall(),[])
    self.assertEqual(db.execute('PRAGMA integrity_check').fetchone()[0],'ok')
    with self.assertRaises(sqlite3.IntegrityError):db.execute("INSERT INTO business_order_contracts VALUES(1,99,99,99,1,1,'bad')")
    with self.assertRaises(sqlite3.IntegrityError):db.execute("INSERT INTO business_order_changes VALUES(1,99,99,99,1,1,'bad')")
    with self.assertRaises(sqlite3.IntegrityError):db.execute("INSERT INTO business_order_acts VALUES(1,99,99,99,99,99,99,1,1,'bad')")
 def test_valid_links_and_wrong_order(self):
  with sqlite3.connect(':memory:') as db:
   db.execute('PRAGMA foreign_keys=ON')
   for n in range(1,61):db.executescript((ROOT/f'database/{n:03}.sql').read_text())
   db.executescript("""
   INSERT INTO users(id,email,name,role,password_hash) VALUES(1,'owner@example.test','Owner','owner','fixture'),(2,'legal@example.test','Legal','developer','fixture'),(3,'approval@example.test','Approval','developer','fixture');
   INSERT INTO projects(id,title,kind,organization_id) VALUES(1,'Client','client',1);
   INSERT INTO legal_entities(id,organization_id,name,registration,address) VALUES(1,1,'Seller','A','Street');
   INSERT INTO counterparties(id,organization_id,name) VALUES(1,1,'Buyer');
   INSERT INTO counterparty_contacts(id,organization_id,counterparty_id,name,email) VALUES(1,1,1,'Buyer','buyer@example.test');
   INSERT INTO client_orders(id,organization_id,project_id,counterparty_id,contact_id,title,request_text,client_name,contact_name,contact_email,created_by,created_at) VALUES(1,1,1,1,1,'Order A','Scope','Buyer','Buyer','buyer@example.test',1,1),(2,1,1,1,1,'Order B','Scope','Buyer','Buyer','buyer@example.test',1,1);
   INSERT INTO client_offers(id,order_id,revision,scope,currency) VALUES(1,1,1,'Scope','EUR'),(2,2,1,'Scope','EUR');
   INSERT INTO client_stages(id,order_id,offer_id,project_id,title,scope,due_on,amount_minor) VALUES(1,1,1,1,'A','Scope','2030-01-01',100),(2,2,2,1,'B','Scope','2030-01-01',100);
   INSERT INTO client_deliveries(id,stage_id,project_id,revision,result_text,submitted_by,submitted_at) VALUES(1,1,1,1,'A',1,1),(2,2,1,1,'B',1,1);
   INSERT INTO documents(id,project_id,title,kind) VALUES(1,1,'Contract','contract');
   INSERT INTO document_versions(document_id,revision,sha256,bytes,actor_id) VALUES(1,1,printf('%064d',0),CAST('%PDF-1.4 fixture %%EOF' AS BLOB),1);
   INSERT INTO contracts(id,organization_id,project_id,entity_id,counterparty_id,reference,created_by,created_at) VALUES(1,1,1,1,1,'Contract A',1,1);
   INSERT INTO contract_revisions(id,contract_id,project_id,revision,title,party_snapshot,responsible_id,seller_signer,seller_authority,buyer_signer,buyer_authority,currency,amount_minor,signed_on,starts_on,ends_on,notice_on,renewal_terms,document_id,document_revision,document_hash,created_by,created_at,activated_by,activated_at,activation_note) VALUES(1,1,1,1,'Contract','{}',1,'S','Authority','B','Authority','EUR',100,'2026-01-01','2026-01-01','2030-01-01','2030-01-01','None',1,1,printf('%064d',0),1,1,1,1,'Verified');
   INSERT INTO pm_scope_versions VALUES(1,1,'Scope','{}',1,1);
   INSERT INTO pm_changes(project_id,number,baseline_version,order_id,title,proposed_scope,reason,calendar_before,calendar_after,currency,amount_minor,payment_due,status,actor_id,created_at) VALUES(1,1,1,1,'Change A','Scope','Reason','{}','{}','EUR',100,'2030-01-01','pending',1,1),(1,2,1,2,'Change B','Scope','Reason','{}','{}','EUR',100,'2030-01-01','pending',1,1);
   INSERT INTO preparation_templates(id,project_id,kind,revision,body,sha256,created_by,created_at) VALUES(1,1,'acceptance',1,'Act',printf('%064d',0),1,1);
   INSERT INTO preparations(id,project_id,kind,title,editor_id,lawyer_id,approver_id,created_at) VALUES(1,1,'acceptance','Act',1,2,3,1);
   INSERT INTO preparation_revisions(id,project_id,preparation_id,kind,revision,template_id,body,evidence_hash,created_by,created_at) VALUES(1,1,1,'acceptance',1,1,'Act',printf('%064d',0),1,1);
   INSERT INTO business_order_contracts VALUES(1,1,1,1,1,1,'Verified');
   """)
   with self.assertRaises(sqlite3.IntegrityError):db.execute("INSERT INTO business_order_changes VALUES(1,1,1,2,1,1,'Wrong order')")
   with self.assertRaises(sqlite3.IntegrityError):db.execute("INSERT INTO business_order_acts VALUES(1,1,1,1,1,2,2,1,1,'Wrong order')")
   with self.assertRaises(sqlite3.IntegrityError):db.execute("INSERT INTO business_order_acts VALUES(1,1,1,1,1,2,1,1,1,'Wrong delivery')")
   db.execute("INSERT INTO business_order_changes VALUES(1,1,1,1,1,1,'Correct order')")
   db.execute("INSERT INTO business_order_acts VALUES(1,1,1,1,1,1,1,1,1,'Correct order')")
   self.assertEqual(db.execute('PRAGMA foreign_key_check').fetchall(),[])
if __name__=='__main__':unittest.main(verbosity=2)
