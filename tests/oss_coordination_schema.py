import sqlite3, unittest
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
class Coordination(unittest.TestCase):
    def test_upgrade(self):
        db=sqlite3.connect(':memory:');self.addCleanup(db.close);db.execute('PRAGMA foreign_keys=ON')
        for p in sorted((ROOT/'database').glob('*.sql')):
            if int(p.stem)<61:db.executescript(p.read_text())
        db.execute("INSERT INTO users(id,email,name,role,password_hash) VALUES(1,'owner@example.test','Owner','owner','fixture'),(2,'other@example.test','Other','manager','fixture')")
        db.execute("INSERT INTO organization_members VALUES(1,1,'owner'),(1,2,'manager')")
        db.execute("INSERT INTO projects(id,title,kind,organization_id) VALUES(1,'First','oss',1),(2,'Second','oss',1)")
        for i in (1,2):
            db.execute('INSERT INTO oss_projects(project_id,slug,upstream,public_title,description,published) VALUES(?,?,?,?,?,1)',(i,'project-'+str(i),'owner/repo','Public','Description'))
            db.execute('INSERT INTO oss_lines(id,project_id,label,branch) VALUES(?,?,?,?)',(i,i,'Main','main'))
            db.execute('INSERT INTO oss_line_releases(id,project_id,line_id,tag,commit_sha,github_release_id,title,notes,published_at,published_by) VALUES(?,?,?,?,?,?,?,?,1,1)',(i,i,i,'v1','a'*40,i,'Public','Notes'))
        before=db.execute('SELECT * FROM oss_line_releases ORDER BY id').fetchall();db.executescript((ROOT/'database/061.sql').read_text());self.assertEqual(before,db.execute('SELECT * FROM oss_line_releases ORDER BY id').fetchall())
        q='INSERT INTO oss_line_policies(project_id,line_id,duty_id,backup_id,compatibility,documentation_path,updated_at) VALUES(?,?,?,?,?,?,1)'
        db.execute(q,(1,1,1,2,'{}','README.md'))
        for args in [(1,2,1,2,'{}','README.md'),(2,2,1,1,'{}','README.md')]:
            with self.assertRaises(sqlite3.IntegrityError):db.execute(q,args)
        q='INSERT INTO oss_release_evidence(project_id,line_id,release_id,evidence,evidence_hash,verified_at) VALUES(?,?,?,?,?,1)'
        db.execute(q,(1,1,1,'{}','a'*64))
        for args in [(1,1,2,'{}','a'*64),(2,2,2,'{}','bad')]:
            with self.assertRaises(sqlite3.IntegrityError):db.execute(q,args)
        self.assertEqual(db.execute('PRAGMA foreign_key_check').fetchall(),[]);self.assertEqual(db.execute('PRAGMA integrity_check').fetchone()[0],'ok')
if __name__=='__main__':unittest.main()
