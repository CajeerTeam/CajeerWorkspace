import sqlite3
import unittest
from pathlib import Path
ROOT = Path(__file__).resolve().parents[1]
class DeliveryIntegrationSchema(unittest.TestCase):
    def setUp(self):
        d=self.db=sqlite3.connect(':memory:');self.addCleanup(d.close)
        d.execute('PRAGMA foreign_keys=ON')
        for p in sorted((ROOT/'database').glob('*.sql')):
            if int(p.stem)<63:d.executescript(p.read_text())
        d.execute("INSERT INTO users(id,email,name,role,password_hash) VALUES(1,'owner@example.test','Owner','owner','fixture')")
        d.execute("INSERT INTO organization_members VALUES(1,1,'owner')")
        d.execute("INSERT INTO projects(id,title,kind,organization_id) VALUES(1,'First','internal',1),(2,'Second','internal',1)")
        d.execute("INSERT INTO github_repositories(id,project_id,repository_id,installation_id,full_name) VALUES(1,1,1,1,'example/repo')")
        self.h='a'*64
        d.execute("INSERT INTO project_releases(id,project_id,repository_binding,repository_generation,tag,commit_sha,changelog,artifact_name,artifact_sha256,required_checks,responsible_id,creator_id,request_key,created_at,state,evidence,evidence_hash,verified_at,confirmed_at,confirmed_by) VALUES(1,1,1,1,'v1',?,'notes','app.zip',?,'[]',1,1,'key',1,'confirmed','{}',?,1,1,1)",('a'*40,self.h,self.h))
        before=d.execute('SELECT * FROM project_releases').fetchall()
        d.executescript((ROOT/'database/063.sql').read_text())
        self.assertEqual(before,d.execute('SELECT * FROM project_releases').fetchall())
    def test_isolation_and_idempotency(self):
        d=self.db;h=self.h
        ins='INSERT INTO delivery_integration_receipts VALUES(?,?,?,?,?,?,?,?,?)'
        d.execute(ins,(1,1,h,'github',1,h,h,10,None))
        d.execute(ins,(1,1,h,'logs',1,h,h,10,20))
        for row in [(1,1,h,'github',1,h,h,11,None),(2,1,h,'github',1,h,h,10,None),(1,1,h,'fake',1,h,h,10,None),(1,1,h,'bots',0,h,h,10,None),(1,1,h,'logs',2,h,h,10,None),(1,1,h,'logs',2,h,h,10,10),(1,1,h,'book',1,h,h,10,20)]:
            with self.assertRaises(sqlite3.IntegrityError):d.execute(ins,row)
        d.execute('DELETE FROM delivery_integration_receipts WHERE expires_at<=?',(20,))
        self.assertEqual(d.execute('SELECT provider FROM delivery_integration_receipts').fetchall(),[('github',)])
        d.execute("INSERT INTO delivery_integration_checks VALUES(1,1,?,'unavailable',11)",(h,))
        self.assertEqual(d.execute('SELECT confirmed_at FROM delivery_integration_receipts').fetchone()[0],10)
        with self.assertRaises(sqlite3.IntegrityError):d.execute("INSERT INTO delivery_integration_checks VALUES(2,1,?,'matched',11)",(h,))
        self.assertEqual(d.execute('PRAGMA foreign_key_check').fetchall(),[])
        self.assertEqual(d.execute('PRAGMA integrity_check').fetchone()[0],'ok')
if __name__=='__main__':unittest.main()
