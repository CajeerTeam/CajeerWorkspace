"""Schema 55 upgrade, foreign-key scope and immutable snapshot prerequisites."""
import hashlib
import pathlib
import sqlite3
import unittest
ROOT=pathlib.Path(__file__).resolve().parents[1]
class CompanySchema(unittest.TestCase):
    def setUp(self):
        self.db=sqlite3.connect(':memory:');self.addCleanup(self.db.close);self.db.execute('PRAGMA foreign_keys=ON')
        for p in sorted((ROOT/'database').glob('*.sql')):
            if int(p.stem)<55:self.db.executescript(p.read_text())
        self.db.executescript("""
            INSERT INTO users(id,email,name,role,password_hash) VALUES(1,'owner@example.test','Owner','owner','fixture'),(2,'reviewer@example.test','Reviewer','viewer','fixture');
            INSERT INTO organizations(id,name) VALUES(2,'Second');
            INSERT INTO organization_members VALUES(1,1,'owner');
            INSERT INTO projects(id,title,kind,organization_id) VALUES(1,'One','internal',1),(2,'Two','internal',2);
            INSERT INTO legal_entities(id,organization_id,name,registration,address) VALUES(1,1,'One','A','A'),(2,1,'Other','B','B'),(3,2,'Foreign','C','C');
            INSERT INTO finance_book_periods(id,organization_id,entity_id,starts_on,ends_on) VALUES(1,1,1,'2026-01-01','2026-01-31'),(2,1,2,'2026-01-01','2026-01-31'),(3,2,3,'2026-01-01','2026-01-31');
        """)
        self.old={t[0]:self.db.execute('SELECT * FROM '+t[0]).fetchall() for t in self.db.execute("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")}
        self.db.executescript((ROOT/'database/055.sql').read_text())
    def test_existing_rows_unchanged(self):
        for table,rows in self.old.items():self.assertEqual(rows,self.db.execute('SELECT * FROM '+table).fetchall(),table)
        self.assertEqual(self.db.execute('PRAGMA foreign_key_check').fetchall(),[])
        self.assertEqual(self.db.execute('PRAGMA integrity_check').fetchone()[0],'ok')
    def test_entity_period_scope_and_review(self):
        sql='INSERT INTO accountant_grants(organization_id,entity_id,period_id,reviewer_id,issued_by,issued_at,expires_at) VALUES(?,?,?,?,?,?,?)'
        self.db.execute(sql,(1,1,1,2,1,100,200))
        for args in [(1,1,2,2,1,100,200),(1,3,3,2,1,100,200),(1,1,1,1,1,100,200),(1,1,1,2,1,100,99)]:
            with self.assertRaises(sqlite3.IntegrityError):self.db.execute(sql,args)
        fp=hashlib.sha256(b'period').hexdigest();self.db.execute("INSERT INTO accountant_reviews(grant_id,fingerprint,decision,note,created_at) VALUES(1,?,'confirmed','OK',150)",(fp,))
        with self.assertRaises(sqlite3.IntegrityError):self.db.execute("INSERT INTO accountant_reviews(grant_id,fingerprint,decision,note,created_at) VALUES(1,?,'discrepancy','Changed',151)",(fp,))
        self.db.execute('UPDATE accountant_grants SET revoked_at=150 WHERE id=1')
        self.assertEqual(self.db.execute('SELECT id FROM accountant_grants WHERE reviewer_id=2 AND revoked_at IS NULL AND expires_at>149').fetchall(),[])
        self.assertEqual(self.db.execute('SELECT * FROM organization_members WHERE user_id=2').fetchall(),[])
    def test_approval_scope(self):
        sql='INSERT INTO portfolio_scenarios(organization_id,actor_id,request_key,selected,note,snapshot_json,sha256,created_at) VALUES(?,?,?,?,?,?,?,?)';args=(1,1,'a'*32,2,'reason','[]','b'*64,100)
        self.db.execute(sql,args)
        with self.assertRaises(sqlite3.IntegrityError):self.db.execute(sql,args)
        self.assertEqual(self.db.execute('SELECT selected FROM portfolio_scenarios WHERE organization_id=2').fetchall(),[])
if __name__=='__main__':unittest.main(verbosity=2)
